<?php

declare(strict_types=1);

namespace App\Application\Migrations;

use App\Application\Access\Exception\AccessTokenRefused;
use App\Application\Access\Exception\TokenForOneFile;
use App\Application\Access\Exception\TypeNotReadable;
use App\Application\Access\Reader;
use App\Application\Access\VisibleTypes;
use App\Application\Migrations\Exception\MigrationNotFound;
use App\Application\Migrations\Port\FailedObjectStore;
use App\Application\PageSize;
use App\Application\Types\Exception\TypeNotFound;
use App\Domain\Migrations\MigrationId;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\TypeName;

final readonly class ListFailedObjects
{
    public function __construct(private VisibleTypes $types, private GetMigration $getMigration, private FailedObjectStore $failedObjects) {}

    /**
     * Of all objects there are, so only for somebody who sees everything of the type. To others nothing says that they do not.
     *
     * @throws TypeNotFound
     * @throws TypeNotReadable
     * @throws TokenForOneFile
     * @throws AccessTokenRefused
     * @throws MigrationNotFound also when something of the type is kept back
     */
    public function __invoke(Reader $reader, TypeName $type, MigrationId $id, PageSize $size, ?ObjectId $after): FailedObjectPage
    {
        if (!$this->types->find($reader, $type)->isWhole) {
            throw MigrationNotFound::of($type, $id);
        }

        $found = $this->failedObjects->page(($this->getMigration)($type, $id), $size, $after);
        $page = new FailedObjects(...\array_slice(iterator_to_array($found, false), 0, $size->value));

        return new FailedObjectPage($page, \count($found) > $size->value ? $page->last()?->id : null);
    }
}
