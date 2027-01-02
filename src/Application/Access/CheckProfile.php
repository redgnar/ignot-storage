<?php

declare(strict_types=1);

namespace App\Application\Access;

use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\Filter\FilterParser;
use App\Application\Objects\Filter\ParameterUse;
use App\Application\Objects\LocatedField;
use App\Domain\Access\CheckedVersions;
use App\Domain\Access\Document\ProfileDocument;
use App\Domain\Access\Document\TypeRuleDocument;
use App\Domain\Access\ParameterName;
use App\Domain\Access\Visibility;
use App\Domain\Access\WriteAction;
use App\Domain\Types\Change\FieldBeginnings;
use App\Domain\Types\Exception\NameNotValid;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Type;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeRepository;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;
use Ingot\JsonPointer;

/** Holds a profile to the types it names. */
final readonly class CheckProfile
{
    public function __construct(private TypeRepository $types) {}

    public function __invoke(ProfileDocument $profile): ErrorReport
    {
        $declared = array_map(static fn(ParameterName $parameter): string => $parameter->value, $profile->parameters);
        $findings = $used = [];
        $everyFilterIsRead = true;

        foreach ($profile->types as $name => $rule) {
            $at = JsonPointer::fromSegments(['types', $name]);
            $fields = $this->type((string) $name)?->definition->fields;

            if ($fields === null) {
                $findings[] = new MappingError($at, 'profile.unknown_type', \sprintf('There is no type "%s". It has to be defined first.', $name), $name);
                $everyFilterIsRead = $everyFilterIsRead && $rule->filters() === [];

                continue;
            }

            $ofFields = [...self::fields($fields, $rule, $at->append('fields'))];
            array_push($findings, ...$ofFields, ...self::writes($rule, $at));

            foreach ($rule->filters() as $member => $filter) {
                $place = JsonPointer::fromSegments(['types', $name, ...explode('/', $member)]);

                try {
                    $parameters = iterator_to_array(FilterParser::parameters($filter->expression, $fields));
                } catch (QueryNotValid $refusal) {
                    foreach ($refusal->findings as $finding) {
                        $findings[] = new MappingError($place, $finding->code, $finding->message, $filter->expression);
                    }

                    $everyFilterIsRead = false;

                    continue;
                }

                foreach (array_unique(array_map(static fn(ParameterUse $use): string => $use->parameter->value, $parameters)) as $parameter) {
                    $used[] = $parameter;

                    if (!\in_array($parameter, $declared, true)) {
                        $findings[] = new MappingError($place, 'profile.unknown_parameter', \sprintf('"%s" is not one of the "parameters" of the profile.', $parameter), $parameter);
                    }
                }
            }

            if ($ofFields === []) {
                array_push($findings, ...self::impossible((string) $name, $rule, $fields));
            }
        }

        // A filter that cannot be read may be the one that uses it.
        foreach ($everyFilterIsRead ? array_diff($declared, $used) : [] as $index => $parameter) {
            $findings[] = new MappingError(JsonPointer::fromSegments(['parameters', $index]), 'profile.unused_parameter', \sprintf('No filter compares anything with "given.%s".', $parameter), $parameter);
        }

        return ErrorReport::of(...$findings);
    }

    /** Of the types it names, as they are now. To be asked before it is checked: what changes in between is another version. */
    public function versions(ProfileDocument $profile): CheckedVersions
    {
        $versions = [];

        foreach (array_keys($profile->types) as $name) {
            $type = $this->type((string) $name);

            if ($type !== null) {
                $versions[$type->definition->name->value] = $type->version->major;
            }
        }

        return new CheckedVersions($versions);
    }

    public static function unknownField(JsonPointer $at, int|string $path): MappingError
    {
        return new MappingError($at, 'profile.unknown_field', \sprintf('The type has no field "%s".', $path), $path);
    }

    /** @return Type|null null when there is no such type */
    private function type(string $type): ?Type
    {
        try {
            $found = $this->types->find(new TypeName($type));
        } catch (NameNotValid) {
            return null;
        }

        return $found?->isActive() === true ? $found : null;
    }

    /** @return \Generator<int, MappingError> */
    private static function writes(TypeRuleDocument $rule, JsonPointer $at): \Generator
    {
        if ($rule->may?->create !== null || $rule->may?->change !== null) {
            return;
        }

        foreach (['classifications' => $rule->classifications, 'fields' => $rule->fields] as $member => $visibilities) {
            foreach (array_keys($visibilities, Visibility::Write, true) as $name) {
                yield new MappingError($at->append($member)->append($name), 'profile.write_without_may', 'Nothing can be written: "may" says neither "create" nor "change".', 'write');
            }
        }
    }

    /** @return \Generator<int, MappingError> */
    private static function impossible(string $type, TypeRuleDocument $document, Fields $fields): \Generator
    {
        try {
            $rule = $document->of($type, new CheckedVersions());
        } catch (ValueNotValid|NameNotValid) {
            // What is wrong with it is a finding already.
            return;
        }

        foreach ([WriteAction::Create, WriteAction::Change] as $action) {
            foreach (WriteFit::findings($rule, $fields, new FieldBeginnings(), $action)->errors as $finding) {
                // The filters were read with their parameters.
                if (str_starts_with($finding->code, 'profile.')) {
                    yield $finding;
                }
            }
        }
    }

    /** @return \Generator<int, MappingError> */
    private static function fields(Fields $fields, TypeRuleDocument $rule, JsonPointer $at): \Generator
    {
        foreach ($rule->fields as $path => $visibility) {
            $field = LocatedField::find($fields, (string) $path);

            if ($field === null) {
                yield self::unknownField($at->append($path), $path);
            } elseif ($field instanceof LocatedField && $field->part !== null && $field->path() !== $field->part->name->value) {
                $whole = $field->part;

                if ($visibility->showsMoreThan($rule->fields[$whole->name->value] ?? $rule->classifications[$whole->classification->value] ?? Visibility::Hide)) {
                    yield new MappingError($at->append($path), 'profile.rule_without_effect', \sprintf('Of the whole "%s" less is seen. Say what is seen of it first.', $whole->name->value), $visibility->value);
                }
            }
        }
    }
}
