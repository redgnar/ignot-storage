<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Access;

use App\Application\Access\AffectedProfiles;
use App\Domain\Access\SeenPart;
use App\Domain\Access\Visibility;
use App\Domain\Access\WidenedField;
use App\Domain\Types\Field\MaskedPart;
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
                'shows_more' => array_map(static fn(WidenedField $field): array => ['field' => $field->field->value, 'from' => $field->before->visibility->value, 'to' => $field->now->visibility->value, 'message' => \sprintf('It was %s, and is %s now.', self::words($field->before), self::words($field->now))], iterator_to_array($profile->shown, false)),
            ];
        }

        return $affected;
    }

    private static function words(SeenPart $seen): string
    {
        return match ($seen->visibility) {
            Visibility::Show => 'shown',
            Visibility::Hide => 'hidden',
            Visibility::Mask => match ($seen->masked) {
                MaskedPart::LastCharacters => 'masked except for the end of its text',
                MaskedPart::Year => 'masked except for its year',
                MaskedPart::Nothing => 'masked as a whole',
            },
        };
    }
}
