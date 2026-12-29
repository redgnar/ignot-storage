<?php

declare(strict_types=1);

namespace App\Application\Objects\Port;

use App\Application\Objects\ObjectQuery;
use App\Application\Objects\ObjectViews;

interface ObjectReader
{
    /** One more than fits on the page, when there is one: it says that another page follows. */
    public function read(ObjectQuery $query): ObjectViews;
}
