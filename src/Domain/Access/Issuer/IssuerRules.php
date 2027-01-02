<?php

declare(strict_types=1);

namespace App\Domain\Access\Issuer;

use App\Domain\Access\Issuer\Document\IssuerDocument;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;
use Ingot\JsonPointer;

/** What a schema cannot state about an issuer, and what can be said without its profiles. */
final class IssuerRules
{
    public static function check(IssuerDocument $issuer): ErrorReport
    {
        return ErrorReport::of(
            ...self::repeated('keys', ['id'], array_map(static fn(IssuerKey $key): string => $key->id->value, $issuer->keys)),
            ...self::repeated('profiles', [], array_column($issuer->profiles, 'value')),
            ...self::sources($issuer),
        );
    }

    /**
     * @param list<string> $at where the name is in the entry
     * @param array<int, string> $names
     *
     * @return \Generator<int, MappingError>
     */
    private static function repeated(string $member, array $at, array $names): \Generator
    {
        foreach (array_diff_key($names, array_unique($names)) as $index => $name) {
            yield new MappingError(JsonPointer::fromSegments([$member, $index, ...$at]), 'issuer.repeated', \sprintf('"%s" is there already.', $name), $name);
        }
    }

    /** @return \Generator<int, MappingError> */
    private static function sources(IssuerDocument $issuer): \Generator
    {
        if (\count($issuer->profiles) > 1 && $issuer->profileClaim === null) {
            yield new MappingError(JsonPointer::fromSegments(['profile_claim']), 'issuer.profile_claim_missing', 'With several profiles, a claim says which one a token is for.');
        }

        foreach ($issuer->values as $parameter => $source) {
            if (!$source->saysOneThing()) {
                yield new MappingError(JsonPointer::fromSegments(['values', $parameter]), 'issuer.value_not_clear', 'It is either "fixed" or comes from a "claim".');
            }
        }
    }
}
