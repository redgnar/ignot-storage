<?php

declare(strict_types=1);

namespace App\Domain\Migrations;

use App\Domain\Types\Type;
use App\Domain\Types\TypeName;

interface MigrationRepository
{
    public function nextId(): MigrationId;

    public function add(Type $type, Migration $migration, MigrationRequest $request): void;

    public function find(TypeName $type, MigrationId $id): ?Migration;

    /** Nobody else can change it until the end of the transaction. */
    public function lock(TypeName $type, MigrationId $id): ?Migration;

    public function save(Migration $migration): void;

    /** What was asked for. */
    public function requestOf(Migration $migration): MigrationRequest;

    /** All of a type, the newest first. */
    public function ofType(Type $type): Migrations;

    /** From here on until goesOn() it is one that a run gets no further with, also when the process dies. */
    public function begins(Migration $migration): void;

    public function breaksOff(Migration $migration, \Exception $failure): void;

    public function goesOn(Migration $migration): void;

    /** Those with something left to do, the oldest first, and after them those that the last run got no further with. */
    public function open(\DateTimeImmutable $now): Migrations;
}
