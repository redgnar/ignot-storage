<?php

declare(strict_types=1);

namespace ContractRegister\Tests;

use ContractRegister\Register\GeneratedRegister;
use ContractRegister\Store\NewObject;
use ContractRegister\Store\ObjectType;
use PHPUnit\Framework\TestCase;

final class GeneratedRegisterTest extends TestCase
{
    public function testTheSameSeedGivesTheSameRegister(): void
    {
        // GIVEN
        $register = self::objects(120, 1);

        // WHEN
        $again = self::objects(120, 1);
        $another = self::objects(120, 2);

        // THEN
        self::assertEquals($register, $again);
        self::assertSame([], array_intersect_key($register, $another));
    }

    public function testALargerRegisterHasTheObjectsOfASmallerOne(): void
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
    private static function objects(int $counterparties, int $seed): array
    {
        $objects = [];

        foreach (new GeneratedRegister($counterparties, $seed)->batches() as $batch) {
            foreach ($batch as $object) {
                self::assertArrayNotHasKey($object->id->value, $objects);
                $objects[$object->id->value] = $object;
            }
        }

        return $objects;
    }
}
