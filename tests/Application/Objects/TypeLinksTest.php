<?php

declare(strict_types=1);

namespace App\Tests\Application\Objects;

use App\Application\Objects\TypeLink;
use App\Application\Objects\TypeLinks;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeNames;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TypeLinksTest extends TestCase
{
    /**
     * @param list<string> $links
     * @param list<string> $order
     */
    #[DataProvider('linked')]
    public function testATypeComesBeforeThoseItPointsAt(array $links, array $order): void
    {
        // WHEN
        $types = new TypeLinks(...array_map(static fn(string $link): TypeLink => new TypeLink(...array_map(static fn(string $name): TypeName => new TypeName($name), explode(' ', $link))), $links));

        // THEN
        self::assertSame($order, self::ordered($types, $order));

        // Whoever needs only two of them takes those in the same order.
        foreach ($order as $place => $first) {
            foreach (\array_slice($order, $place + 1) as $second) {
                self::assertSame([$first, $second], self::ordered($types, [$second, $first]));
            }
        }
    }

    /** @return iterable<string, array{list<string>, list<string>}> */
    public static function linked(): iterable
    {
        yield 'against the alphabet' => [['note unit', 'note contract', 'unit contract'], ['note', 'unit', 'contract']];
        yield 'over one that is not asked for' => [['z y', 'y a'], ['z', 'a']];
        yield 'two that point at the same one' => [['a z', 'b z'], ['b', 'a', 'z']];
        yield 'each other, and both at a third one' => [['a b', 'b a', 'b c'], ['a', 'b', 'c']];
        yield 'itself' => [['b b', 'b a'], ['b', 'a']];
        yield 'nothing' => [['b a'], ['b', 'a', 'c', 'd']];
    }

    /**
     * @param list<string> $names
     *
     * @return list<string>
     */
    private static function ordered(TypeLinks $links, array $names): array
    {
        return array_map(static fn(TypeName $name): string => $name->value, $links->referringFirst(new TypeNames(...array_map(static fn(string $name): TypeName => new TypeName($name), $names))));
    }
}
