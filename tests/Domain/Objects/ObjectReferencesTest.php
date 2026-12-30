<?php

declare(strict_types=1);

namespace App\Tests\Domain\Objects;

use App\Domain\Objects\ObjectContentParser;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Objects\ObjectReference;
use App\Domain\Objects\ObjectReferences;
use App\Tests\Domain\Types\DefinitionTestCase;

final class ObjectReferencesTest extends DefinitionTestCase
{
    public function testEveryReferenceIsFoundWhereverItIs(): void
    {
        // GIVEN
        $reference = static fn(string $name, string $to): \stdClass => self::field(['name' => $name, 'kind' => 'reference', 'to' => $to]);
        $fields = self::parse([
            self::field(['name' => 'note']),
            $reference('customer', 'customer'),
            $reference('empty', 'customer'),
            self::field(['name' => 'delivery', 'kind' => 'structure', 'fields' => [self::field([]), $reference('depot', 'place')]]),
            self::field(['name' => 'items', 'kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => [self::field([]), $reference('product', 'product')]]]),
            self::field(['name' => 'related', 'kind' => 'list', 'of' => ['kind' => 'reference', 'to' => 'order']]),
            self::field(['name' => 'tags', 'kind' => 'list', 'of' => ['kind' => 'text']]),
        ])->fields;

        // WHEN
        $references = ObjectReferences::in($fields, ObjectContentParser::parse($fields, strtr(
            '{"note": "x", "customer": "1", "delivery": {"depot": "2"}, "items": [{"product": "3"}, {"status": "x"}, {"product": "4"}], "related": ["5", "1"], "tags": ["a"]}',
            array_combine(['"1"', '"2"', '"3"', '"4"', '"5"'], array_map(static fn(int $number): string => '"' . self::id($number)->value . '"', range(1, 5))),
        )));

        // THEN
        self::assertSame(
            ['/customer customer 1', '/delivery/depot place 2', '/items/0/product product 3', '/items/2/product product 4', '/related/0 order 5', '/related/1 order 1'],
            array_map(static fn(ObjectReference $one): string => \sprintf('%s %s %s', $one->at->toString(), $one->to->value, substr($one->id->value, -1)), iterator_to_array($references)),
        );
    }

    public function testIdsAreInTheirOrderAndEachOfThemOnce(): void
    {
        // WHEN
        $ids = new ObjectIds(self::id(3), self::id(1), self::id(3));

        // THEN
        self::assertEquals([self::id(1), self::id(3)], iterator_to_array($ids));
        self::assertCount(2, $ids);
        self::assertTrue($ids->has(self::id(3)));
        self::assertFalse($ids->has(self::id(2)));
    }

    private static function id(int $number): ObjectId
    {
        return new ObjectId(\sprintf('0195c1a2-7b3e-7f10-9c44-%012d', $number));
    }
}
