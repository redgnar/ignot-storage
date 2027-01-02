<?php

declare(strict_types=1);

namespace App\Application\Definitions\Port;

use App\Application\Definitions\DirectoryPath;

interface DefinitionDirectories
{
    public function at(DirectoryPath $path): DefinitionDirectory;
}
