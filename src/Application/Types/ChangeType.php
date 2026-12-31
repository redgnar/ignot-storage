<?php

declare(strict_types=1);

namespace App\Application\Types;

use App\Application\Objects\Port\ChangeReader;
use App\Application\Types\Exception\DefinitionLockTaken;
use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\Port\DefinitionLock;
use App\Application\Types\Port\GrowingTables;
use App\Application\Types\Port\TypeIndexes;
use App\Domain\Types\Exception\DefinitionNotValid;
use App\Domain\Types\Exception\TypeNeedsMigration;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeRepository;
use Psr\Clock\ClockInterface;

final readonly class ChangeType
{
    public function __construct(
        private GetType $getType,
        private DefinitionLock $lock,
        private TypeRepository $types,
        private ReferencedTypes $referencedTypes,
        private ChangeReader $changes,
        private GrowingTables $tables,
        private TypeIndexes $indexes,
        private ClockInterface $clock,
    ) {}

    /**
     * Repeating it changes nothing, or finishes what was interrupted.
     *
     * @throws TypeNotFound
     * @throws DefinitionNotValid
     * @throws TypeNeedsMigration
     * @throws DefinitionLockTaken
     */
    public function __invoke(TypeName $name, TypeDefinition $definition): void
    {
        // What is refused anyway does not wait for others.
        ($this->getType)($name)->change($definition, $this->clock->now());

        $this->lock->holdForLong(function () use ($name, $definition): void {
            $type = ($this->getType)($name);
            $former = $type->definition;
            $major = $type->version->major;
            $type->change($definition, $this->clock->now());

            if (!$former->equals($definition)) {
                $this->referencedTypes->check($definition);
                $this->referencedTypes->checkDependents($definition);
                $growth = new TypeGrowth($former, $definition, $major, $this->changes->newest($type));
                // In this order the definition never names a column, a table or an index that is not there.
                $this->tables->prepare($growth);
                $this->indexes->build($definition, $major);
                $this->tables->switch($growth, fn() => $this->types->save($type));
            }

            $this->tables->finish($definition, $major);
            $this->indexes->dropOthers($definition, $major);
        });
    }
}
