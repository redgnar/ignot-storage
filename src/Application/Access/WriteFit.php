<?php

declare(strict_types=1);

namespace App\Application\Access;

use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\Filter\FilterParser;
use App\Domain\Access\TypeRule;
use App\Domain\Access\Visibility;
use App\Domain\Access\WriteAction;
use App\Domain\Types\Change\FieldBeginnings;
use App\Domain\Types\Change\PlacedField;
use App\Domain\Types\Change\PlacedFields;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\ListField;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;
use Ingot\JsonPointer;

/** Whether what a rule allows can be done with the fields of a type. */
final class WriteFit
{
    /** @return ErrorReport why nobody can do it with this rule, each at the place that allows it. Nothing when the rule does not allow it */
    public static function findings(TypeRule $rule, Fields $fields, FieldBeginnings $beginnings, WriteAction $action): ErrorReport
    {
        $permission = $rule->may->of($action);

        if ($permission === null) {
            return ErrorReport::of();
        }

        $at = JsonPointer::fromSegments(['types', $rule->type->value, 'may', $action->value]);
        $filter = $permission->filter?->expression;
        $findings = $action === WriteAction::Delete ? [] : [...self::fields($rule, $fields, $action, $at)];

        try {
            if ($filter !== null && FilterParser::names($filter, $fields, static fn(FieldPath $path): bool => $beginnings->of($path)->value > $rule->checked->value)) {
                $findings[] = RuleFit::otherField($at->append('filter'), $filter);
            }
        } catch (QueryNotValid $refusal) {
            foreach ($refusal->findings as $finding) {
                $findings[] = new MappingError($at->append('filter'), $finding->code, $finding->message, $filter);
            }
        }

        return ErrorReport::of(...$findings);
    }

    /** @return \Generator<int, MappingError> */
    private static function fields(TypeRule $rule, Fields $fields, WriteAction $action, JsonPointer $at): \Generator
    {
        $inside = [];

        foreach (PlacedFields::of($fields) as $placed) {
            if ($placed->part !== null) {
                $inside[$placed->part->path->value][] = $placed;
            } elseif ($action === WriteAction::Create && $placed->field->required && $rule->visibilityAt($placed) !== Visibility::Write) {
                yield self::requiredField($at, $placed);
            }
        }

        foreach (PlacedFields::of($fields) as $path => $placed) {
            $parts = $inside[$path] ?? [];

            if ($parts === [] || $rule->visibilityAt($placed) !== Visibility::Write) {
                continue;
            }

            $closed = array_filter($parts, static fn(PlacedField $part): bool => $rule->visibilityAt($part) !== Visibility::Write);

            if ($placed->field instanceof ListField) {
                // An entry has no name by which the store could keep what was not sent of it.
                foreach ($closed as $part) {
                    yield new MappingError($at, 'profile.part_not_writable', \sprintf('The list "%s" is written as a whole, and "%s" in it is not "write". Say "show" for the list, or "write" for everything in it.', $path, $part->path->value), $part->path->value);
                }
            } elseif (\count($closed) < \count($parts)) {
                foreach (array_filter($closed, static fn(PlacedField $part): bool => $part->field->required) as $part) {
                    yield self::requiredField($at, $part);
                }
            }
        }
    }

    private static function requiredField(JsonPointer $at, PlacedField $field): MappingError
    {
        return new MappingError($at, 'profile.required_not_writable', \sprintf('"%s" has to have a value, and is not "write".', $field->path->value), $field->path->value);
    }
}
