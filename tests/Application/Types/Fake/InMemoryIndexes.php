<?php

declare(strict_types=1);

namespace App\Tests\Application\Types\Fake;

use App\Application\Types\Port\LookupIndexes;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\TypeDefinition;

final class InMemoryIndexes implements LookupIndexes
{
    /** @var list<string> */
    public array $calls = [];

    public bool $breaks = false;

    public function build(TypeDefinition $definition, MajorVersion $major): void
    {
        if ($this->breaks) {
            throw new \RuntimeException('The database went away.');
        }

        $this->calls[] = \sprintf('build %d', \count($definition->lookups));
    }

    public function dropOthers(TypeDefinition $definition, MajorVersion $major): void
    {
        $this->calls[] = \sprintf('drop others than %d', \count($definition->lookups));
    }
}
