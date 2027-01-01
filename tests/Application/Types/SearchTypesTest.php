<?php

declare(strict_types=1);

namespace App\Tests\Application\Types;

use App\Application\PageSize;
use App\Application\Types\SearchTypes;
use App\Application\Types\SearchWords;
use App\Application\Types\TypePage;
use App\Application\Types\TypeSummary;
use App\Tests\Application\Access\Readers;
use App\Tests\Application\Types\Fake\InMemoryCatalogue;
use PHPUnit\Framework\TestCase;

final class SearchTypesTest extends TestCase
{
    public function testTheNextPageStartsAfterTheLastTypeOfThisOne(): void
    {
        // GIVEN
        $search = new SearchTypes(new InMemoryCatalogue(['a', 'b', 'c', 'd']));

        // WHEN
        $first = $search(Readers::ofAll('a', 'b', 'c', 'd'), SearchWords::in(''), new PageSize(2), null);
        $second = $search(Readers::ofAll('a', 'b', 'c', 'd'), SearchWords::in(''), new PageSize(2), $first->next);

        // THEN
        self::assertSame([['a', 'b'], 'b'], [self::names($first), $first->next?->value]);
        self::assertSame([['c', 'd'], null], [self::names($second), $second->next]);
    }

    public function testNothingFoundIsAnEmptyLastPage(): void
    {
        // WHEN
        $page = new SearchTypes(new InMemoryCatalogue([]))(Readers::ofAll('a'), SearchWords::in(''), new PageSize(2), null);

        // THEN
        self::assertCount(0, $page->types);
        self::assertNull($page->next);
    }

    public function testATypeWithoutARuleIsNotListed(): void
    {
        // WHEN
        $page = new SearchTypes(new InMemoryCatalogue(['a', 'b', 'c', 'd']))(Readers::ofAll('b', 'd', 'gone'), SearchWords::in(''), new PageSize(2), null);

        // THEN
        self::assertSame(['b', 'd'], self::names($page));
        self::assertNull($page->next);
    }

    public function testItLooksForEachWord(): void
    {
        // WHEN
        $page = new SearchTypes(new InMemoryCatalogue(['order', 'sales', 'sales_order']))(Readers::ofAll('order', 'sales', 'sales_order'), SearchWords::in('order sales'), new PageSize(2), null);

        // THEN
        self::assertSame(['sales_order'], self::names($page));
    }

    public function testWordsAreSeparatedByAnySpace(): void
    {
        // WHEN
        $words = SearchWords::in(" sales\u{00A0} order\n");

        // THEN
        self::assertSame(['sales', 'order'], iterator_to_array($words));
    }

    /** @return list<string> */
    private static function names(TypePage $page): array
    {
        return array_values(array_map(static fn(TypeSummary $type): string => $type->name->value, iterator_to_array($page->types)));
    }
}
