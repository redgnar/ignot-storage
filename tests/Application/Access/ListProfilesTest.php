<?php

declare(strict_types=1);

namespace App\Tests\Application\Access;

use App\Application\Access\ListProfiles;
use App\Application\Access\ProfileSummary;
use App\Application\PageSize;
use App\Domain\Access\ProfileName;
use PHPUnit\Framework\Attributes\TestWith;

final class ListProfilesTest extends AccessTestCase
{
    /** @param list<string> $names */
    #[TestWith([2, null, ['a', 'b'], 'b'])]
    #[TestWith([2, 'a', ['b', 'c'], null])]
    #[TestWith([3, null, ['a', 'b', 'c'], null])]
    #[TestWith([1, 'c', [], null])]
    public function testAPageNamesTheNextOne(int $size, ?string $cursor, array $names, ?string $next): void
    {
        // GIVEN
        foreach (['b', 'a', 'c'] as $name) {
            $this->save($name, '{"description": "A.", "types": {"unit": {}}}');
        }

        // WHEN
        $page = new ListProfiles($this->profiles)(new PageSize($size), $cursor === null ? null : new ProfileName($cursor));

        // THEN
        self::assertSame($names, array_map(static fn(ProfileSummary $profile): string => $profile->name->value, iterator_to_array($page->profiles)));
        self::assertSame($next, $page->next?->value);
    }
}
