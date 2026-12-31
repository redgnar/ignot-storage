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

    /** Those with something left to do, the oldest first. */
    public function open(\DateTimeImmutable $now): Migrations;
}
