<?php

declare(strict_types=1);

namespace App\Application\Access;

use App\Application\Access\Port\ProfileCatalogue;
use App\Application\PageSize;
use App\Domain\Access\ProfileName;

final readonly class ListProfiles
{
    public function __construct(private ProfileCatalogue $catalogue) {}

    public function __invoke(PageSize $size, ?ProfileName $cursor): ProfilePage
    {
        $found = $this->catalogue->list($size, $cursor);
        $page = $found->first($size);

        return new ProfilePage($page, \count($found) > $size->value ? $page->last()?->name : null);
    }
}
