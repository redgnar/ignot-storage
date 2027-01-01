<?php

declare(strict_types=1);

namespace App\Application\Migrations\Port;

use App\Application\Migrations\FailedObjects;
use App\Application\PageSize;
use App\Domain\Migrations\Migration;
use App\Domain\Objects\ObjectId;

/** The objects that did not pass the last migration of a type. */
interface FailedObjectStore
{
    /** Forgets those of the migration before. */
    public function startOver(Migration $migration): void;

    public function add(Migration $migration, FailedObjects $objects): void;

    /** By their ids, and one more than fits on the page, when there is one: it says that another page follows. */
    public function page(Migration $migration, PageSize $size, ?ObjectId $after): FailedObjects;
}
