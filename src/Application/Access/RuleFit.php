<?php

declare(strict_types=1);

namespace App\Application\Access;

use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\Filter\FilterParser;
use App\Application\Objects\LocatedField;
use App\Domain\Access\TypeRule;
use App\Domain\Types\Change\FieldBeginnings;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Field\Fields;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;
use Ingot\JsonPointer;

/** Whether a rule still means the fields of a type that it was written for. */
final class RuleFit
{
    /** @return ErrorReport why the rule opens nothing of the type, each with its place in the document of the profile */
    public static function findings(TypeRule $rule, Fields $fields, FieldBeginnings $beginnings): ErrorReport
    {
        $at = JsonPointer::fromSegments(['types', $rule->type->value]);
        $isAnother = static fn(FieldPath $path): bool => $beginnings->of($path)->value > $rule->checked->value;
        $findings = [];

        foreach ($rule->fields as $field) {
            $path = $field->field->value;

            if (LocatedField::find($fields, $path) === null) {
                $findings[] = CheckProfile::unknownField($at->append('fields')->append($path), $path);
            } elseif ($isAnother($field->field)) {
                $findings[] = self::otherField($at->append('fields')->append($path), $path);
            }
        }

        try {
            if ($rule->filter !== null && FilterParser::names($rule->filter->expression, $fields, $isAnother)) {
                $findings[] = self::otherField($at->append('filter'), $rule->filter->expression);
            }
        } catch (QueryNotValid $refusal) {
            foreach ($refusal->findings as $finding) {
                $findings[] = new MappingError($at->append('filter'), $finding->code, $finding->message, $rule->filter->expression);
            }
        }

        return ErrorReport::of(...$findings);
    }

    private static function otherField(JsonPointer $at, string $input): MappingError
    {
        return new MappingError($at, 'profile.other_field', 'A migration has put another field under a name that is used here. Save the profile again when it is right for that one.', $input);
    }
}
