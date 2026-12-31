<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Access;

use App\Application\Access\AffectedProfiles;
use App\Domain\Access\WidenedField;
use Ingot\Error\MappingError;

/** The one place that gives what a change does to the profiles its shape in JSON. */
final readonly class AffectedProfilesJson
{
    /** @return list<array{name: string, findings: list<array<string, string>>, shows_more: list<array<string, string>>}> */
    public static function of(AffectedProfiles $profiles): array
    {
        $affected = [];

        foreach ($profiles as $profile) {
            $affected[] = [
                'name' => $profile->name->value,
                'findings' => array_map(static fn(MappingError $error): array => ['pointer' => $error->pointer->toString(), 'code' => $error->code, 'message' => $error->message], $profile->findings->errors),
                'shows_more' => array_map(static fn(WidenedField $field): array => ['field' => $field->field->value, 'from' => $field->before->value, 'to' => $field->now->value], iterator_to_array($profile->shown, false)),
            ];
        }

        return $affected;
    }
}
