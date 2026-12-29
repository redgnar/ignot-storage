<?php

declare(strict_types=1);

namespace App\Tests\Application\Types;

use App\Application\Types\SearchTypes;
use App\Application\Types\TypePage;
use App\Tests\Application\Types\Fake\InMemoryCatalogue;
use PHPUnit\Framework\TestCase;

final class SearchTypesTest extends TestCase
{
    public function testTheNextPageStartsAfterTheLastTypeOfThisOne(): void
    {
        // GIVEN
        $search = new SearchTypes(new InMemoryCatalogue(['a', 'b', 'c', 'd']));

        // WHEN
        $first = $search('', 2, null);
        $second = $search('', 2, $first->next);

        // THEN
        self::assertSame([['a', 'b'], 'b'], [self::names($first), $first->next]);
        self::assertSame([['c', 'd'], null], [self::names($second), $second->next]);
    }

    public function testNothingFoundIsAnEmptyLastPage(): void
    {
        // WHEN
        $page = new SearchTypes(new InMemoryCatalogue([]))('', 2, null);

        // THEN
        self::assertSame([[], null], [$page->types, $page->next]);
    }

    public function testItLooksForEachWord(): void
    {
        // GIVEN
        $catalogue = new InMemoryCatalogue([]);

        // WHEN
        new SearchTypes($catalogue)(" sales\u{00A0} order\n", 2, null);

        // THEN
        self::assertSame(['sales', 'order'], $catalogue->words);
    }

    /** @return list<string> */
    private static function names(TypePage $page): array
    {
        return array_column($page->types, 'name');
    }
}
