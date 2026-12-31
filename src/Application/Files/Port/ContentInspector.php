<?php

declare(strict_types=1);

namespace App\Application\Files\Port;

use App\Application\Files\InspectedContent;
use App\Application\Files\LocalFile;

interface ContentInspector
{
    public function inspect(LocalFile $file): InspectedContent;
}
