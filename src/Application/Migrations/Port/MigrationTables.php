<?php

declare(strict_types=1);

namespace App\Application\Migrations\Port;

use App\Application\Migrations\CopiedObjects;
use App\Application\Migrations\FailedObjects;
use App\Domain\Migrations\Migration;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinition;

/** The tables of a major version that is not the active one. Every method can be repeated after it was interrupted. */
interface MigrationTables
{
    /** Makes empty tables for the new version, and removes what an earlier migration left there. */
    public function prepare(Type $type, TypeDefinition $new, MajorVersion $to): void;

    /** Gives the deleted objects what the new version keeps about them. It belongs in a transaction that is not repeated. */
    public function keepDeleted(Type $type, TypeDefinition $new, MajorVersion $to): void;

    /** How many objects have a content in this version. */
    public function count(Type $type, MajorVersion $major): int;

    /** The next objects of the active version by their ids. */
    public function next(Type $type, ?ObjectId $after, int $limit): ObjectIds;

    public function keep(Type $type, TypeDefinition $new, MajorVersion $to, CopiedObjects $objects): void;

    /**
     * The next of the copied objects that share values which are unique in the new version, and are not among the failed ones yet.
     * It is for the time when all objects are copied, and is asked again and again until there is none.
     */
    public function shared(Migration $migration, TypeDefinition $new, int $limit): FailedObjects;

    /**
     * Builds one thing the new tables still miss.
     *
     * @return bool false when nothing is missing any more
     */
    public function complete(TypeDefinition $new, MajorVersion $to): bool;

    /** Drops what is there for a version nobody uses. */
    public function drop(Type $type, MajorVersion $major): void;
}
