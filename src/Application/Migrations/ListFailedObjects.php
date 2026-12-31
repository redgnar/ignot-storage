<?php

declare(strict_types=1);

namespace App\Application\Migrations;

use App\Application\Migrations\Exception\MigrationNotFound;
use App\Application\Migrations\Port\FailedObjectStore;
use App\Application\PageSize;
use App\Application\Types\Exception\TypeNotFound;
use App\Domain\Migrations\MigrationId;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\TypeName;

final readonly class ListFailedObjects
{
    public function __construct(private GetMigration $getMigration, private FailedObjectStore $failedObjects) {}

    /**
     * @throws TypeNotFound
     * @throws MigrationNotFound
     */
    public function __invoke(TypeName $type, MigrationId $id, PageSize $size, ?ObjectId $after): FailedObjectPage
    {
        $found = $this->failedObjects->page(($this->getMigration)($type, $id), $size, $after);
        $page = new FailedObjects(...\array_slice(iterator_to_array($found, false), 0, $size->value));

        return new FailedObjectPage($page, \count($found) > $size->value ? $page->last()?->id : null);
    }
}
