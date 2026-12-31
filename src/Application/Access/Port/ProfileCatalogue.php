<?php

declare(strict_types=1);

namespace App\Application\Access\Port;

use App\Application\Access\ProfileSummaries;
use App\Application\PageSize;
use App\Domain\Access\ProfileName;

interface ProfileCatalogue
{
    /** By name. One more than fits on the page, when there is one: it says that another page follows. */
    public function list(PageSize $size, ?ProfileName $after): ProfileSummaries;
}
