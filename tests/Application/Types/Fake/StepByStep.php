<?php

declare(strict_types=1);

namespace App\Tests\Application\Types\Fake;

use App\Application\Types\Exception\ValuesShared;
use App\Application\Types\Port\GrowingTables;
use App\Application\Types\Port\TypeIndexes;
use App\Application\Types\SharedValues;
use App\Application\Types\TypeGrowth;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\TypeDefinition;

/** Tables and indexes that only say what they were asked for, and can break after any step. */
final class StepByStep implements GrowingTables, TypeIndexes
{
    /** @var list<string> */
    public array $steps = [];

    /**
     * @param string|null $breaksAfter the name of a step
     * @param 'before'|'meanwhile'|null $shared when objects share a value that would be unique
     */
    public function __construct(public ?string $breaksAfter = null, public ?string $shared = null) {}

    public function prepare(TypeGrowth $growth): void
    {
        $this->step('prepare', \sprintf('%d to %d since %s', \count($growth->former->fields), \count($growth->new->fields), $growth->since->value ?? 'the beginning'));
    }

    public function switch(TypeGrowth $growth, callable $save): void
    {
        $save();
        $this->step('switch', (string) \count($growth->new->fields));
    }

    public function finish(TypeDefinition $definition, MajorVersion $major): void
    {
        $this->step('finish', (string) \count($definition->fields));
    }

    public function refuseSharedValues(TypeDefinition $definition, MajorVersion $major): void
    {
        if ($this->shared === 'before') {
            throw ValuesShared::in($definition->name, new SharedValues());
        }
    }

    public function build(TypeDefinition $definition, MajorVersion $major): void
    {
        $this->step('build', (string) \count($definition->fields));

        if ($this->shared === 'meanwhile') {
            $this->shared = null;

            throw ValuesShared::in($definition->name, new SharedValues());
        }
    }

    public function dropOthers(TypeDefinition $definition, MajorVersion $major): void
    {
        $this->step('drop', (string) \count($definition->fields));
    }

    private function step(string $name, string $about): void
    {
        $this->steps[] = $name . ' ' . $about;

        if ($this->breaksAfter === $name) {
            throw new \RuntimeException('Interrupted.');
        }
    }
}
