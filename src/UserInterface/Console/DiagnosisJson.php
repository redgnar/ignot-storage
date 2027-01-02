<?php

declare(strict_types=1);

namespace App\UserInterface\Console;

use App\Application\Diagnostics\Advice\SlowList;
use App\Application\Diagnostics\Advice\TypeAdvice;
use App\Application\Diagnostics\CountedShape;
use App\Application\Diagnostics\Diagnosis;
use App\Application\Diagnostics\Trouble;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Lookup;

/** What the text says, for a program. */
final class DiagnosisJson
{
    public static function of(Diagnosis $diagnosis): string
    {
        return json_encode([
            'at' => self::moment($diagnosis->at),
            'works' => $diagnosis->works(),
            'troubles' => array_map(self::trouble(...), $diagnosis->troubles),
            'types' => array_map(self::type(...), $diagnosis->types),
        ], \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION);
    }

    /** @return array<string, mixed> */
    private static function trouble(Trouble $trouble): array
    {
        return ['trouble' => $trouble->kind->value] + ($trouble->migration === null
            ? ['command' => $trouble->command?->value, 'last_run' => self::moment($trouble->since), 'waiting' => $trouble->waiting]
            : ['type' => $trouble->migration->type->value, 'migration' => $trouble->migration->id->value, 'created_at' => self::moment($trouble->since)]);
    }

    /** @return array<string, mixed> */
    private static function type(TypeAdvice $type): array
    {
        return [
            'type' => $type->type->value,
            'counted_since' => self::moment($type->countedSince),
            'lists' => \count($type->lists),
            'calls' => array_sum(array_map(static fn(CountedShape $one): int => $one->calls, $type->lists)),
            'slowest_typical_seconds' => $type->lists === [] ? null : round(max(array_map(static fn(CountedShape $one): float => $one->typical, $type->lists)), 6),
            'slow_lists' => array_map(self::slow(...), $type->slow),
            'slow_lists_with_too_few_calls' => $type->tooFew,
            'unused_lookups' => array_map(LookupJson::one(...), iterator_to_array($type->unusedLookups, false)),
            'unused_filterable' => array_map(static fn(FieldPath $path): string => $path->value, $type->unusedFields),
            'unused_searchable' => array_map(static fn(FieldPath $path): string => $path->value, $type->unusedSearchable),
            'use_of_lookups_known_from' => self::moment($type->lookupUseKnown),
            'use_of_filterable_known_from' => self::moment($type->fieldUseKnown),
            'request' => $type->toSend === null ? null : ['method' => 'PUT', 'path' => LookupJson::path($type->type), 'body' => LookupJson::all($type->toSend)],
        ];
    }

    /** @return array<string, mixed> */
    private static function slow(SlowList $slow): array
    {
        $shape = $slow->list->shape;

        return [
            'filter' => $shape->filter?->toString(),
            'condition_of_profile' => $shape->profile?->toString(),
            'sort' => $shape->order(),
            'calls' => $slow->list->calls,
            'total_seconds' => round($slow->list->total, 6),
            'typical_seconds' => round($slow->list->typical, 6),
            'longest_seconds' => round($slow->list->longest, 6),
            'last_at' => self::moment($slow->list->last),
            'lookup' => $slow->advice->lookup instanceof Lookup ? LookupJson::one($slow->advice->lookup) : null,
            'no_lookup_because' => $slow->advice->obstacle?->value,
            'condition_in_the_way' => $slow->advice->condition,
        ];
    }

    /** @return ($moment is null ? null : string) */
    private static function moment(?\DateTimeImmutable $moment): ?string
    {
        return $moment?->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM);
    }
}
