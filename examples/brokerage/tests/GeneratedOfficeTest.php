<?php

declare(strict_types=1);

namespace Brokerage\Tests;

use Brokerage\Office\GeneratedOffice;
use Brokerage\Store\NewObject;
use Brokerage\Store\ObjectType;
use PHPUnit\Framework\TestCase;

final class GeneratedOfficeTest extends TestCase
{
    public function testTheSameSeedGivesTheSameOffice(): void
    {
        // GIVEN
        $office = self::objects(120, 1);

        // WHEN
        $again = self::objects(120, 1);
        $another = self::objects(120, 2);

        // THEN
        self::assertEquals($office, $again);
        self::assertSame([], array_intersect_key($office, $another));
    }

    public function testALargerOfficeHasTheObjectsOfASmallerOne(): void
    {
        // GIVEN
        $small = self::objects(150, 1);

        // WHEN
        $large = self::objects(350, 1);

        // THEN
        self::assertEquals($small, array_intersect_key($large, $small));
    }

    public function testEveryTypeHasObjects(): void
    {
        // WHEN
        $types = array_map(static fn(NewObject $object): string => $object->type->value, self::objects(120, 1));

        // THEN
        self::assertEqualsCanonicalizing(array_column(ObjectType::cases(), 'value'), array_values(array_unique($types)));
    }

    /** @return array<string, NewObject> */
    private static function objects(int $customers, int $seed): array
    {
        $objects = [];

        foreach (new GeneratedOffice($customers, $seed)->batches() as $batch) {
            foreach ($batch as $object) {
                self::assertArrayNotHasKey($object->id->value, $objects);
                $objects[$object->id->value] = $object;
            }
        }

        return $objects;
    }
}
