<?php

declare(strict_types=1);

namespace App\Tests\Application\Access;

use App\Application\Access\Reader;
use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\FileScope;
use App\Domain\Access\GivenValue;
use App\Domain\Access\GivenValues;
use App\Domain\Access\ParameterName;
use App\Domain\Access\ProfileName;
use App\Domain\Access\TypeRules;
use App\Domain\Objects\CallerIdentity;

final class Readers
{
    private const array EVERYTHING = ['classifications' => ['public' => 'show', 'internal' => 'show', 'pii' => 'show']];

    public static function ofAll(string ...$types): Reader
    {
        return self::with(array_fill_keys($types, []));
    }

    /**
     * @param array<string, string|array<string, mixed>> $types a filter, or what differs from a rule that shows everything
     * @param array<string, string|int> $values
     */
    public static function with(array $types, array $values = [], ?FileScope $only = null, ?string $writesAs = null): Reader
    {
        return new Reader(new ProfileName('reader'), self::rules($types, array_keys($values)), new GivenValues(...array_map(
            static fn(string $name, string|int $value): GivenValue => new GivenValue(new ParameterName($name), $value),
            array_keys($values),
            $values,
        )), $only, $writesAs === null ? null : new CallerIdentity($writesAs));
    }

    /**
     * @param array<string, string|array<string, mixed>> $types
     * @param list<string> $parameters
     */
    private static function rules(array $types, array $parameters): TypeRules
    {
        $rules = array_map(static fn(string|array $rule): array => (\is_string($rule) ? ['filter' => $rule] : $rule) + self::EVERYTHING, $types);
        $profile = json_encode(['description' => 'Reads.', 'parameters' => $parameters, 'types' => $rules], \JSON_THROW_ON_ERROR);

        return new AccessDocuments()->profile($profile)->named(new ProfileName('reader'))->types;
    }
}
