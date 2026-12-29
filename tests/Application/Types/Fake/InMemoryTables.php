<?php

declare(strict_types=1);

namespace App\Tests\Application\Types\Fake;

use App\Application\Types\Port\TypeTables;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeName;

final class InMemoryTables implements TypeTables
{
    /** @var array<string, TypeDefinition> */
    public array $tables = [];

    public int $created = 0;

    public bool $breaks = false;

    public function create(TypeDefinition $definition, MajorVersion $major): void
    {
        $table = $definition->name->value . ' ' . $major->value;

        if (isset($this->tables[$table])) {
            throw new \RuntimeException('The table exists.');
        }

        $this->tables[$table] = $definition;
        ++$this->created;

        if ($this->breaks) {
            throw new \RuntimeException('The database went away.');
        }
    }

    public function drop(TypeName $type, MajorVersion $major): void
    {
        unset($this->tables[$type->value . ' ' . $major->value]);
    }
}
