<?php

declare(strict_types=1);

namespace App\Application\Objects\Port;

use App\Application\Objects\TypeLinks;

interface TypeLinkReader
{
    /** Of all types. */
    public function links(): TypeLinks;
}
