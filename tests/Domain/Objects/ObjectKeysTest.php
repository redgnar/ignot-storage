<?php

declare(strict_types=1);

namespace App\Tests\Domain\Objects;

use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Objects\ObjectKey;
use App\Domain\Objects\ObjectKeys;
use App\Domain\Types\TypeName;
use PHPUnit\Framework\TestCase;

final class ObjectKeysTest extends TestCase
{
    public function testEachObjectIsThereOnceByItsTypeAndId(): void
    {
        // WHEN
        $keys = self::keys('unit 2', 'contract 1', 'unit 1', 'unit 2');

        // THEN
        self::assertCount(3, $keys);
        self::assertSame(['contract 1', 'unit 1', 'unit 2'], self::listed($keys));
        self::assertTrue($keys->has(new TypeName('contract'), self::id(1)));
        self::assertFalse($keys->has(new TypeName('contract'), self::id(2)));
        self::assertCount(0, $keys->idsOf(new TypeName('note')));
        self::assertCount(0, new ObjectKeys());
        self::assertCount(2, $keys->types());
    }

    public function testSomeAreAddedAndOthersTakenAway(): void
    {
        // GIVEN
        $keys = self::keys('unit 1', 'unit 2', 'contract 1');

        // THEN
        self::assertSame(['contract 1', 'contract 2', 'note 1', 'unit 1', 'unit 2', 'unit 3'], self::listed($keys->with(self::keys('unit 1', 'unit 3', 'contract 2'), self::keys('note 1'))));
        self::assertSame(['contract 1', 'unit 1', 'unit 2'], self::listed($keys->with()));
        self::assertSame(['unit 1'], self::listed($keys->without(self::keys('unit 2', 'contract 1', 'note 1'))));
        self::assertSame(['note 1', 'note 2'], self::listed(ObjectKeys::ofType(new TypeName('note'), new ObjectIds(self::id(2), self::id(1)))));
        self::assertCount(3, new ObjectIds(self::id(1), self::id(2))->with(new ObjectIds(self::id(2), self::id(3))));
    }

    private static function keys(string ...$keys): ObjectKeys
    {
        return new ObjectKeys(...array_map(static fn(string $key): ObjectKey => new ObjectKey(new TypeName(explode(' ', $key)[0]), self::id((int) explode(' ', $key)[1])), $keys));
    }

    /** @return list<string> */
    private static function listed(ObjectKeys $keys): array
    {
        $listed = [];

        foreach ($keys->types() as $type) {
            foreach ($keys->idsOf($type) as $id) {
                $listed[] = $type->value . ' ' . (int) substr($id->value, -12);
            }
        }

        return $listed;
    }

    private static function id(int $number): ObjectId
    {
        return new ObjectId(\sprintf('0195c1a2-7b3e-7f10-9c44-%012d', $number));
    }
}
