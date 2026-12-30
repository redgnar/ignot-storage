<?php

declare(strict_types=1);

namespace App\Application\Types;

use App\Application\Types\Exception\DefinitionLockTaken;
use App\Application\Types\Port\DefinitionLock;
use App\Application\Types\Port\TypeTables;
use App\Domain\Types\Exception\DefinitionNotValid;
use App\Domain\Types\Exception\TypeAlreadyDefined;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeRepository;
use Psr\Clock\ClockInterface;

final readonly class DefineType
{
    public function __construct(
        private DefinitionLock $lock,
        private TypeRepository $types,
        private TypeTables $tables,
        private ReferencedTypes $referencedTypes,
        private ClockInterface $clock,
    ) {}

    /**
     * Repeating it with the same definition changes nothing, or finishes what was interrupted.
     *
     * @throws DefinitionNotValid
     * @throws TypeAlreadyDefined
     * @throws DefinitionLockTaken
     */
    public function __invoke(TypeDefinition $definition): void
    {
        $this->lock->hold(function () use ($definition): void {
            $type = $this->types->find($definition->name) ?? Type::define($this->types->nextId(), $definition, $this->clock->now());
            $type->redefine($definition);

            if ($type->isActive()) {
                return;
            }

            $this->referencedTypes->check($definition);
            $this->types->save($type);
            // Under the lock, a type that is not active was abandoned, maybe with a part of its table.
            $this->tables->drop($definition->name, $type->version->major);
            $this->tables->create($definition, $type->version->major);
            $type->activate();
            $this->types->save($type);
        });
    }
}
