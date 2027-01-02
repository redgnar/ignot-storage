<?php

declare(strict_types=1);

namespace App\Application\Migrations;

use App\Application\Migrations\Port\DefinitionSwitch;
use App\Application\Types\Exception\DefinitionLockTaken;
use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\GetType;
use App\Application\Types\Port\DefinitionLock;
use App\Domain\Migrations\Exception\MigrationNotValid;
use App\Domain\Migrations\Migration;
use App\Domain\Migrations\MigrationId;
use App\Domain\Migrations\MigrationRepository;
use App\Domain\Migrations\MigrationRequest;
use App\Domain\Types\Exception\TypeIsMigrating;
use App\Domain\Types\Exception\UnexpectedVersion;
use App\Domain\Types\ExpectedVersion;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeNames;
use App\Domain\Types\TypeRepository;
use Psr\Clock\ClockInterface;

/** Makes the job, and leaves the work to the command that runs it. */
final readonly class StartMigration
{
    public function __construct(
        private GetType $getType,
        private PlanMigration $planMigration,
        private DefinitionLock $lock,
        private DefinitionSwitch $switch,
        private TypeRepository $types,
        private MigrationRepository $migrations,
        private ClockInterface $clock,
    ) {}

    /**
     * From its end on nobody writes objects of the type.
     *
     * @throws TypeNotFound
     * @throws TypeIsMigrating
     * @throws UnexpectedVersion
     * @throws MigrationNotValid
     * @throws DefinitionLockTaken
     */
    public function __invoke(TypeName $name, MigrationRequest $request, ?ExpectedVersion $expected = null): MigrationId
    {
        // What is refused anyway does not wait for others.
        $this->check($name, $request, $expected);
        $id = $this->migrations->nextId();

        $this->lock->holdForLong(function () use ($name, $request, $expected, $id): void {
            $this->check($name, $request, $expected);
            $this->switch->run(function () use ($name, $request, $id): void {
                // A write that has begun ends first.
                $this->switch->close(new TypeNames($name));
                $type = ($this->getType)($name);
                $type->beginMigration($id);
                $this->types->save($type);
                $this->migrations->add($type, Migration::of($id, $name, $type->version, $this->clock->now()), $request);
            });
        });

        return $id;
    }

    /**
     * @throws TypeNotFound
     * @throws TypeIsMigrating
     * @throws UnexpectedVersion
     * @throws MigrationNotValid
     */
    private function check(TypeName $name, MigrationRequest $request, ?ExpectedVersion $expected): void
    {
        $type = ($this->getType)($name);
        $type->refuseWhileMigrating();
        $expected?->check($type->version);
        ($this->planMigration)($type, $request);
    }
}
