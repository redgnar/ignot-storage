<?php

declare(strict_types=1);

namespace App\Application\Migrations;

use App\Application\Migrations\Exception\MigrationNotFound;
use App\Application\Migrations\Port\MigrationLock;
use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Objects\Port\WriteTransaction;
use App\Application\Types\Exception\DefinitionLockTaken;
use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\GetType;
use App\Domain\Migrations\Exception\MigrationAlreadySwitched;
use App\Domain\Migrations\MigrationId;
use App\Domain\Migrations\MigrationRepository;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeRepository;
use Psr\Clock\ClockInterface;

final readonly class AbandonMigration
{
    public function __construct(
        private GetType $getType,
        private WriteTransaction $transaction,
        private MigrationRepository $migrations,
        private TypeRepository $types,
        private MigrationLock $lock,
        private RemoveLeftTables $removeLeftTables,
        private ClockInterface $clock,
    ) {}

    /**
     * Repeating it changes nothing.
     *
     * @throws TypeNotFound
     * @throws MigrationNotFound
     * @throws MigrationAlreadySwitched
     * @throws WriteInterrupted
     */
    public function __invoke(TypeName $name, MigrationId $id): void
    {
        $this->transaction->run(function () use ($name, $id): void {
            ($this->getType)($name);
            $migration = $this->migrations->lock($name, $id) ?? throw MigrationNotFound::of($name, $id);

            if ($migration->abandon($this->clock->now())) {
                // Only now, because it can have switched while the lock was waited for.
                $type = ($this->getType)($name);
                $type->abandonMigration();
                $this->migrations->save($migration);
                $this->types->save($type);
            }
        });

        // Whoever is working on it notices, and removes the tables itself.
        if (!$this->lock->take($name)) {
            return;
        }

        try {
            ($this->removeLeftTables)($name, $id);
        } catch (DefinitionLockTaken) {
            // The next run of the migrations removes them.
        } finally {
            $this->lock->release($name);
        }
    }
}
