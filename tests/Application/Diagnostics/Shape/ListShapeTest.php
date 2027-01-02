<?php

declare(strict_types=1);

namespace App\Tests\Application\Diagnostics\Shape;

use App\Application\Diagnostics\Shape\ListShape;
use App\Infrastructure\Diagnostics\ShapeDocument;
use App\Tests\Application\Diagnostics\CountedLists;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ListShapeTest extends TestCase
{
    /** @param non-empty-list<string> $filters that differ only in their values or their order */
    #[DataProvider('shapes')]
    public function testListsThatDifferInValuesOrOrderAreOne(string $shape, array $filters): void
    {
        // GIVEN
        $lists = new CountedLists();

        foreach ($filters as $filter) {
            // WHEN
            $found = ListShape::of($lists->query($filter));

            // THEN
            self::assertSame($shape . ', sort id', $found->toString(), $filter);
            self::assertEquals($found, ShapeDocument::read(ShapeDocument::write($found)));
            self::assertStringNotContainsString('secret', ShapeDocument::write($found) . $found->key());
        }
    }

    /** @return iterable<array{string, non-empty-list<string>}> */
    public static function shapes(): iterable
    {
        $fifty = implode(', ', array_map(static fn(int $number): string => \sprintf('"secret%d"', $number), range(1, 50)));

        yield ['no filter', ['']];
        yield ['status == ? and unit == ?', ['unit == "secret" and status == "secret"', 'status == "b" and unit == "c"', 'status == "b" and (unit == "c" and status == "b")', 'unit in ["a"] and status == "b"']];
        yield ['unit in ?', ['unit in ["a", "secret"]', \sprintf('unit in [%s]', $fifty), 'unit == "a" or unit == "b"', 'unit == "a" or unit in ["b", "c"]', 'unit in ["b", "c"] or unit == "a" or unit == "d"']];
        yield ['unit != ?', ['unit != "secret"', 'not (unit == "a")', \sprintf('unit not in [%s]', $fifty)]];
        yield ['n1 < ? and n1 >= ?', ['n1 >= 5 and n1 < 9', 'n1 < 7 and n1 >= 6 and n1 >= 1']];
        yield ['id in ?', ['id == "0195c1a2-7b3e-7f10-9c44-00000000000a"', 'id in ["0195c1a2-7b3e-7f10-9c44-00000000000a", "0195c1a2-7b3e-7f10-9c44-00000000000b"]']];
        yield ['id not in ? and unit == ?', ['unit == "secret" and id != "0195c1a2-7b3e-7f10-9c44-00000000000a"', 'not (id in ["0195c1a2-7b3e-7f10-9c44-00000000000a"]) and unit == "a"']];
        yield ['n1 == null', ['n1 == null', 'not (n1 != null)']];
        yield ['ends_on != null', ['ends_on != null']];
        yield ['(n1 != ? or n1 == null)', ['n1 != 7']];
        // One after the other, and not one value of each.
        yield ['(status == ? and unit == ? or status == ? and unit == ?)', ['(unit == "a" and status == "b") or (status == "c" and unit == "d")']];
        yield ['(n1 < ? or unit in ?)', ['unit == "a" or n1 < 5 or unit == "b"', 'unit in ["a", "b"] or n1 < 1']];
        yield ['(status == ? or unit == ?)', ['unit == "a" or status == "b"']];
        yield ['some(tags == ?)', ['tags == "a"']];
        yield ['some(tags in ?)', ['tags in ["a", "b", "c"]']];
        yield ['none(tags in ?)', ['tags not in ["a", "b"]']];
        yield ['none(tags != null)', ['tags == null']];
        yield ['note contains ? and unit == ?', ['unit == "a" and note contains "secret"']];
        yield ['not (note contains ?)', ['not (note contains "secret")']];
    }

    public function testTheOrderAndTheConditionOfAProfileArePartOfIt(): void
    {
        // GIVEN
        $lists = new CountedLists();

        // WHEN
        $shape = ListShape::of($lists->query('unit == "a"', '-ends_on', 'status == "secret"'));

        // THEN
        self::assertSame('unit == ?, sort -ends_on, with the condition of a profile', $shape->toString());
        self::assertStringContainsString('status', ShapeDocument::write($shape));
        self::assertEquals($shape, ShapeDocument::read(ShapeDocument::write($shape)));
        self::assertCount(4, array_unique(array_map(static fn(ListShape $one): string => $one->key(), [
            $shape,
            ListShape::of($lists->query('unit == "a"', 'ends_on', 'status == "secret"')),
            ListShape::of($lists->query('unit == "a"', '-ends_on')),
            ListShape::of($lists->query('unit == "a" and status == "b"', '-ends_on')),
        ])));
    }
}
