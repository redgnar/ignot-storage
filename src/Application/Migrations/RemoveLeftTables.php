<?php

declare(strict_types=1);

namespace App\Application\Migrations;

use App\Application\Migrations\Port\MigrationTables;
use App\Application\Objects\Port\WriteTransaction;
use App\Application\Types\Exception\DefinitionLockTaken;
use App\Application\Types\GetType;
use App\Application\Types\Port\DefinitionLock;
use App\Domain\Files\FileRepository;
use App\Domain\Migrations\Migration;
use App\Domain\Migrations\MigrationId;
use App\Domain\Migrations\MigrationRepository;
use App\Domain\Migrations\MigrationState;
use App\Domain\Types\Type;
use App\Domain\Types\TypeName;
use Psr\Clock\ClockInterface;

/** Needs the lock of the migrations of the type. */
final readonly class RemoveLeftTables
{
    private const int FILES_AT_ONCE = 1000;

    public function __construct(
        private GetType $getType,
        private DefinitionLock $lock,
        private MigrationRepository $migrations,
        private MigrationTables $tables,
        private FileRepository $files,
        private WriteTransaction $transaction,
        private ClockInterface $clock,
    ) {}

    /**
     * Repeating it changes nothing, or finishes what was interrupted.
     *
     * @throws DefinitionLockTaken
     */
    public function __invoke(TypeName $name, MigrationId $id): void
    {
        if ($this->migrations->find($name, $id)?->leavesTables($this->clock->now()) !== true) {
            return;
        }

        // Somebody who changes the type at the same time could be about to use one of them.
        $this->lock->holdForLong(function () use ($name, $id): void {
            $migration = $this->migrations->find($name, $id) ?? throw new \LogicException('A migration is never deleted.');
            $type = ($this->getType)($name);

            if ($migration->state === MigrationState::Switched) {
                $this->removeFiles($type, $migration);
                $this->tables->drop($type, $migration->from->major);
            } elseif ($migration->to()->value > $type->version->major->value && $type->migration === null) {
                $this->tables->drop($type, $migration->to());
            }

            $migration->forgetTables();
            $this->migrations->save($migration);
        });
    }

    /** Only the former tables still named those of the fields that went. */
    private function removeFiles(Type $type, Migration $migration): void
    {
        if ($migration->ended === null || !$type->keepsFiles()) {
            return;
        }

        do {
            $files = $this->files->left($type, $migration->ended, self::FILES_AT_ONCE);
            $this->transaction->run(fn() => $this->files->remove($type, $files, $this->clock->now()));
        } while (\count($files) === self::FILES_AT_ONCE);
    }
}
