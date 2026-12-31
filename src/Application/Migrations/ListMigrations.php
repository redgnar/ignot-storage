<?php

declare(strict_types=1);

namespace App\Application\Migrations;

use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\GetType;
use App\Domain\Migrations\MigrationRepository;
use App\Domain\Migrations\Migrations;
use App\Domain\Types\TypeName;

final readonly class ListMigrations
{
    public function __construct(private GetType $getType, private MigrationRepository $migrations) {}

    /**
     * @return Migrations the newest first
     *
     * @throws TypeNotFound
     */
    public function __invoke(TypeName $type): Migrations
    {
        return $this->migrations->ofType(($this->getType)($type));
    }
}
