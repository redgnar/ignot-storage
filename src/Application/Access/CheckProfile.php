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
use App\Domain\Access\TypeRules;
use App\Domain\Access\Visibility;
use App\Domain\Types\Exception\NameNotValid;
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
            if ($name === TypeRules::EVERY_TYPE) {
                $everyFilterIsRead = $everyFilterIsRead && $rule->filter === null;

                continue;
            }

            $at = JsonPointer::fromSegments(['types', $name]);
            $fields = $this->type((string) $name)?->definition->fields;

            if ($fields === null) {
                $findings[] = new MappingError($at, 'profile.unknown_type', \sprintf('There is no type "%s". It has to be defined first.', $name), $name);
                $everyFilterIsRead = $everyFilterIsRead && $rule->filter === null;

                continue;
            }

            array_push($findings, ...self::fields($fields, $rule, $at->append('fields')));

            try {
                $parameters = $rule->filter === null ? [] : iterator_to_array(FilterParser::parameters($rule->filter->expression, $fields));
            } catch (QueryNotValid $refusal) {
                foreach ($refusal->findings as $finding) {
                    $findings[] = new MappingError($at->append('filter'), $finding->code, $finding->message, $rule->filter->expression);
                }

                $everyFilterIsRead = false;

                continue;
            }

            foreach (array_unique(array_map(static fn(ParameterUse $use): string => $use->parameter->value, $parameters)) as $parameter) {
                $used[] = $parameter;

                if (!\in_array($parameter, $declared, true)) {
                    $findings[] = new MappingError($at->append('filter'), 'profile.unknown_parameter', \sprintf('"%s" is not one of the "parameters" of the profile.', $parameter), $parameter);
                }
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
