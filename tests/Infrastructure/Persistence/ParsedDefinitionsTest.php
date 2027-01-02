<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Persistence;

use App\Domain\Types\TypeDefinitionParser;
use App\Infrastructure\Persistence\ParsedDefinitions;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ParsedDefinitionsTest extends TestCase
{
    #[TestWith([ParsedDefinitions::MAX_KEPT, 200, true])]
    #[TestWith([ParsedDefinitions::MAX_KEPT + 1, 200, false])]
    #[TestWith([4, ParsedDefinitions::MAX_LENGTH / 4, true])]
    #[TestWith([4, ParsedDefinitions::MAX_LENGTH / 4 + 1, false])]
    public function testTheOldestIsForgottenWhenThereAreTooManyOrTheyAreTooLong(int $count, int $length, bool $isKept): void
    {
        // GIVEN
        $definitions = new ParsedDefinitions(new TypeDefinitionParser());
        $texts = array_map(static fn(int $number): string => str_pad(\sprintf('{"name": "type_%d", "description": "A type.", "fields": [{"name": "name", "kind": "text", "classification": "internal", "description": "A name."}]}', $number), $length), range(1, $count));
        $parsed = array_map($definitions->of(...), $texts);

        // WHEN
        $newest = $definitions->of($texts[$count - 1]);
        $second = $definitions->of($texts[1]);
        $oldest = $definitions->of($texts[0]);

        // THEN
        self::assertSame([true, true, $isKept], [$newest === $parsed[$count - 1], $second === $parsed[1], $oldest === $parsed[0]]);
    }
}
