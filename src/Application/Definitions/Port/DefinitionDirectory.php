<?php

declare(strict_types=1);

namespace App\Application\Definitions\Port;

use App\Application\Definitions\DefinitionJson;
use App\Application\Definitions\DefinitionPath;
use App\Application\Definitions\DefinitionPaths;
use App\Application\Definitions\Exception\DirectoryNotUsable;

/** Types and profiles as files. */
interface DefinitionDirectory
{
    /**
     * @return DefinitionPaths those that are there, in order. Of a directory that is not there, none
     *
     * @throws DirectoryNotUsable
     */
    public function paths(): DefinitionPaths;

    /**
     * @return DefinitionJson|null null when there is no such file
     *
     * @throws DirectoryNotUsable
     */
    public function read(DefinitionPath $path): ?DefinitionJson;

    /**
     * Makes the directory when there is none. Whoever reads meanwhile finds the former file or this one.
     *
     * @throws DirectoryNotUsable
     */
    public function write(DefinitionPath $path, DefinitionJson $definition): void;
}
