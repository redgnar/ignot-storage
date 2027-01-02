<?php

declare(strict_types=1);

namespace App\Infrastructure\Definitions;

use App\Application\Definitions\DirectoryPath;
use App\Application\Definitions\Port\DefinitionDirectories;
use App\Application\Definitions\Port\DefinitionDirectory;

final readonly class LocalDefinitionDirectories implements DefinitionDirectories
{
    public function at(DirectoryPath $path): DefinitionDirectory
    {
        return new LocalDefinitionDirectory($path);
    }
}
