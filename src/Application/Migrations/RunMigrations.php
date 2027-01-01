<?php

declare(strict_types=1);

namespace App\Application\Migrations;

use App\Application\Migrations\Port\MigrationLock;
use App\Domain\Migrations\Migration;
use App\Domain\Migrations\MigrationRepository;
use Psr\Clock\ClockInterface;

final readonly class RunMigrations
{
    public function __construct(private MigrationRepository $migrations, private MigrationLock $lock, private AdvanceMigration $advance, private ClockInterface $clock) {}

    /**
     * Whoever stops asking for the next one leaves everything as it is, and the next run goes on from there. Several can
     * run at once, each with migrations of other types.
     *
     * @return \Generator<int, MigrationProgress> after each thing that was done
     */
    public function __invoke(): \Generator
    {
        foreach ($this->migrations->open($this->clock->now()) as $open) {
            if (!$this->lock->take($open->type)) {
                continue;
            }

            $isFirst = true;

            try {
                for ($migration = $this->find($open); $migration->isOpen($this->clock->now()); $migration = $this->find($open)) {
                    try {
                        if ($isFirst) {
                            $this->migrations->begins($migration);
                        }

                        ($this->advance)($migration);

                        if ($isFirst) {
                            $this->migrations->goesOn($migration);
                            $isFirst = false;
                        }
                    } catch (\Exception $failure) {
                        $this->keep($migration, $failure);

                        // The others do not wait for this one.
                        yield new MigrationProgress($migration, 0, $failure);

                        break;
                    }

                    $now = $this->find($open);

                    yield new MigrationProgress($now, $now->copied + $now->failed - $migration->copied - $migration->failed);
                }
            } finally {
                $this->lock->release($open->type);
            }
        }
    }

    private function keep(Migration $migration, \Exception $failure): void
    {
        try {
            $this->migrations->breaksOff($migration, $failure);
        } catch (\Exception) {
            // Whatever it was, the first failure is the one to tell.
        }
    }

    private function find(Migration $migration): Migration
    {
        return $this->migrations->find($migration->type, $migration->id) ?? throw new \LogicException('A migration is never deleted.');
    }
}
