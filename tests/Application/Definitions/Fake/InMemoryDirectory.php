<?php

declare(strict_types=1);

namespace App\Tests\Application\Definitions\Fake;

use App\Application\Definitions\DefinitionJson;
use App\Application\Definitions\DefinitionKind;
use App\Application\Definitions\DefinitionPath;
use App\Application\Definitions\DefinitionPaths;
use App\Application\Definitions\DirectoryPath;
use App\Application\Definitions\Port\DefinitionDirectories;
use App\Application\Definitions\Port\DefinitionDirectory;

final class InMemoryDirectory implements DefinitionDirectories, DefinitionDirectory
{
    /** @param array<string, string> $files by their paths */
    public function __construct(public array $files = []) {}

    public function at(DirectoryPath $path): DefinitionDirectory
    {
        return $this;
    }

    public function paths(): DefinitionPaths
    {
        $paths = [];
        ksort($this->files);

        foreach (DefinitionKind::cases() as $kind) {
            foreach (array_keys($this->files) as $path) {
                if (str_starts_with($path, $kind->value . '/')) {
                    $paths[] = new DefinitionPath($kind, substr($path, \strlen($kind->value) + 1, -\strlen(DefinitionPath::ENDING)));
                }
            }
        }

        return new DefinitionPaths(...$paths);
    }

    public function read(DefinitionPath $path): ?DefinitionJson
    {
        return isset($this->files[$path->value]) ? new DefinitionJson($this->files[$path->value]) : null;
    }

    public function write(DefinitionPath $path, DefinitionJson $definition): void
    {
        $this->files[$path->value] = $definition->text;
    }
}
