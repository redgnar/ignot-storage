<?php

declare(strict_types=1);

namespace App\Application\Objects\Selection;

use App\Application\Access\Exception\AccessTokenRefused;
use App\Application\Access\Exception\TokenForOneFile;
use App\Application\Access\Exception\TypeNotReadable;
use App\Application\Access\Reader;
use App\Application\Access\VisibleType;
use App\Application\Access\VisibleTypes;
use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\Port\PointingFieldReader;
use App\Application\Objects\QueryFinding;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\FileField;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\MaskedField;
use App\Domain\Types\Field\ReferenceField;
use App\Domain\Types\Field\StructureField;

/** Turns a text such as "number,customer{name},items{quantity,product{name}}" into a selection. */
final readonly class SelectionParser
{
    public const int MAX_LENGTH = 4000;

    /** The object itself is the first. */
    public const int MAX_LEVELS = 4;

    private const string EVERY_FIELD = '*';

    public function __construct(private VisibleTypes $types, private PointingFieldReader $pointing) {}

    /**
     * @param string $select an empty one asks for every field
     *
     * @throws QueryNotValid with everything that is wrong
     * @throws TypeNotReadable
     * @throws TokenForOneFile
     * @throws AccessTokenRefused
     */
    public function parse(Reader $reader, string $select, VisibleType $type): Selection
    {
        if ($select === '') {
            return Selection::everything($type);
        }

        if (mb_strlen($select) > self::MAX_LENGTH) {
            throw new QueryNotValid(self::finding('query.not_valid', \sprintf('A selection has at most %d characters.', self::MAX_LENGTH)));
        }

        $findings = [];
        $selection = $this->selection(new SelectedTypes($reader, $this->types, $this->pointing), $type, self::names($select), 1, $findings);

        return $findings === [] ? $selection : throw new QueryNotValid(...$findings);
    }

    /**
     * @param list<SelectedName> $names
     * @param list<QueryFinding> $findings
     *
     * @throws TypeNotReadable
     * @throws TokenForOneFile
     * @throws AccessTokenRefused
     */
    private function selection(SelectedTypes $types, VisibleType $type, array $names, int $level, array &$findings): Selection
    {
        $others = [];
        $fields = $this->fields($types, $type->type->definition->fields, $names, $level, $others, $findings);
        $dependents = [];

        foreach ($others as $other) {
            $dependent = $types->dependent($other->name, $type->type->definition->name);

            if ($dependent === null) {
                $findings[] = self::finding('query.unknown_field', \sprintf('The type "%s" has no field "%s", and no type of this name depends on it.', $type->type->definition->name->value, $other->name));
            } elseif ($other->inside === null) {
                $findings[] = self::finding('query.not_valid', \sprintf('Say what to show of the objects of "%s", such as "%1$s{*}".', $other->name));
            } else {
                $dependents[] = $this->opened($types, $dependent, $other->inside, $level, $findings);
            }
        }

        return new Selection($type, $fields, ...$dependents);
    }

    /**
     * @param list<SelectedName> $names
     * @param array<string, SelectedName> $others those that are no fields
     * @param list<QueryFinding> $findings
     */
    private function fields(SelectedTypes $types, Fields $fields, array $names, int $level, array &$others, array &$findings): SelectedFields
    {
        $selected = [];
        $seen = [];

        foreach ($names as $name) {
            if (isset($seen[$name->name])) {
                $findings[] = self::finding('query.not_valid', \sprintf('"%s" is named twice.', $name->name));

                continue;
            }

            $seen[$name->name] = true;
            $field = array_find(iterator_to_array($fields), static fn(Field $field): bool => $field->name->value === $name->name);

            if ($name->name === self::EVERY_FIELD && $name->inside === null) {
                foreach (SelectedFields::all($fields) as $one) {
                    $selected[$one->field->name->value] ??= $one;
                }
            } elseif ($field === null) {
                $others[$name->name] = $name;
            } else {
                $selected[$name->name] = $this->field($types, $field, $name, $level, $findings);
            }
        }

        return new SelectedFields(...array_values($selected));
    }

    /** @param list<QueryFinding> $findings */
    private function field(SelectedTypes $types, Field $field, SelectedName $name, int $level, array &$findings): SelectedField
    {
        $holds = $field instanceof ListField ? $field->of : $field;

        // Nothing behind a mask can be opened, and the braces are passed over, so that one request serves several profiles.
        if ($name->inside === null || $field instanceof MaskedField) {
            return new SelectedField($field);
        }

        if ($holds instanceof ReferenceField) {
            $type = $types->named($holds->to);

            // What is inside the braces cannot be judged without saying something about that type.
            return new SelectedField($field, opened: $type === null ? null : $this->opened($types, $type, $name->inside, $level, $findings));
        }

        if ($holds instanceof StructureField) {
            $others = [];
            $inside = $this->fields($types, $holds->fields, $name->inside, $level, $others, $findings);

            foreach ($others as $other) {
                $findings[] = self::finding('query.unknown_field', \sprintf('"%s" has no field "%s".', $name->name, $other->name));
            }

            return new SelectedField($field, $inside);
        }

        if ($holds instanceof FileField) {
            return new SelectedField($field, facts: self::facts($name, $findings));
        }

        $findings[] = self::finding('query.not_valid', \sprintf('"%s" has nothing inside to select.', $name->name));

        return new SelectedField($field);
    }

    /** @param list<QueryFinding> $findings */
    private static function facts(SelectedName $file, array &$findings): SelectedFacts
    {
        $facts = [];
        $seen = [];

        foreach ($file->inside ?? [] as $name) {
            $fact = $name->inside === null ? FileFact::tryFrom($name->name) : null;

            if (isset($seen[$name->name])) {
                $findings[] = self::finding('query.not_valid', \sprintf('"%s" is named twice.', $name->name));
            } elseif ($name->name === self::EVERY_FIELD && $name->inside === null) {
                array_push($facts, ...FileFact::cases());
            } elseif ($fact === null) {
                $findings[] = self::finding('query.unknown_field', \sprintf('Nothing called "%s" is known about the file "%s", only %s.', $name->name, $file->name, implode(', ', array_column(FileFact::cases(), 'value'))));
            } else {
                $facts[] = $fact;
            }

            $seen[$name->name] = true;
        }

        return new SelectedFacts(...$facts);
    }

    /**
     * @param list<SelectedName> $names
     * @param list<QueryFinding> $findings
     */
    private function opened(SelectedTypes $types, VisibleType $type, array $names, int $level, array &$findings): Selection
    {
        if ($level < self::MAX_LEVELS) {
            return $this->selection($types, $type, $names, $level + 1, $findings);
        }

        $findings[] = self::finding('query.too_deep', \sprintf('A selection goes through at most %d levels of objects, the first ones included. Those of "%s" are one too many.', self::MAX_LEVELS, $type->type->definition->name->value));

        return Selection::everything($type);
    }

    /**
     * @return list<SelectedName>
     *
     * @throws QueryNotValid
     */
    private static function names(string $select): array
    {
        preg_match_all('/[^{},]+|[{},]/', $select, $tokens);
        $at = 0;
        $names = self::list($tokens[0], $at);

        return $at === \count($tokens[0]) ? $names : throw self::unexpected($tokens[0], $at);
    }

    /**
     * @param list<string> $tokens
     *
     * @return non-empty-list<SelectedName>
     *
     * @throws QueryNotValid
     */
    private static function list(array $tokens, int &$at): array
    {
        $names = [];

        do {
            $name = $tokens[$at] ?? '';

            if (\in_array($name, ['', '{', '}', ','], true)) {
                throw self::unexpected($tokens, $at);
            }

            ++$at;
            $inside = null;

            if (($tokens[$at] ?? '') === '{') {
                ++$at;
                $inside = self::list($tokens, $at);

                if (($tokens[$at] ?? '') !== '}') {
                    throw self::unexpected($tokens, $at);
                }

                ++$at;
            }

            $names[] = new SelectedName($name, $inside);
        } while (($tokens[$at] ?? '') === ',' && ++$at > 0);

        return $names;
    }

    /** @param list<string> $tokens */
    private static function unexpected(array $tokens, int $at): QueryNotValid
    {
        $before = mb_strlen(implode('', \array_slice($tokens, 0, $at)));

        return new QueryNotValid(self::finding('query.not_valid', isset($tokens[$at])
            ? \sprintf('Unexpected "%s" after %d characters.', $tokens[$at], $before)
            : 'The selection ends too early.'));
    }

    private static function finding(string $code, string $message): QueryFinding
    {
        return new QueryFinding('select', $code, $message);
    }
}
