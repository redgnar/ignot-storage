<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Domain\Access\Document\ProfileDocument;
use App\Domain\Types\Exception\NameNotValid;
use App\Domain\Types\Field\Classification;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;
use Ingot\JsonPointer;

/** What a schema cannot state about a profile, and what can be said without its types. */
final class ProfileRules
{
    public static function check(ProfileDocument $profile): ErrorReport
    {
        return ErrorReport::of(...self::parameters($profile), ...self::classifications($profile), ...self::everyType($profile));
    }

    /** @return \Generator<int, MappingError> */
    private static function parameters(ProfileDocument $profile): \Generator
    {
        $seen = [];

        foreach ($profile->parameters as $index => $parameter) {
            if (isset($seen[$parameter->value])) {
                yield new MappingError(JsonPointer::fromSegments(['parameters', $index]), 'profile.duplicate_parameter', \sprintf('It is the same as parameter %d.', $seen[$parameter->value]), $parameter->value);
            }

            $seen[$parameter->value] ??= $index;
        }
    }

    /** @return \Generator<int, MappingError> */
    private static function everyType(ProfileDocument $profile): \Generator
    {
        $rule = $profile->types[TypeRules::EVERY_TYPE] ?? null;

        foreach (['filter' => $rule?->filter?->expression, 'fields' => $rule === null || $rule->fields === [] ? null : $rule->fields] as $member => $input) {
            if ($input !== null) {
                yield new MappingError(JsonPointer::fromSegments(['types', TypeRules::EVERY_TYPE, $member]), 'profile.not_for_every_type', 'It names fields, and no field is in every type. The rule for every type has "classifications" only.', $input);
            }
        }
    }

    /** @return \Generator<int, MappingError> */
    private static function classifications(ProfileDocument $profile): \Generator
    {
        foreach ($profile->types as $type => $rule) {
            foreach (array_keys($rule->classifications) as $classification) {
                try {
                    new Classification((string) $classification);
                } catch (NameNotValid $refusal) {
                    yield new MappingError(JsonPointer::fromSegments(['types', $type, 'classifications', $classification]), 'profile.classification_not_valid', $refusal->getMessage(), $classification);
                }
            }
        }
    }
}
