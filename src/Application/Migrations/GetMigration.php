<?php

declare(strict_types=1);

namespace App\Application\Migrations;

use App\Application\Migrations\Exception\MigrationNotFound;
use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\GetType;
use App\Domain\Migrations\Migration;
use App\Domain\Migrations\MigrationId;
use App\Domain\Migrations\MigrationRepository;
use App\Domain\Types\TypeName;

final readonly class GetMigration
{
    public function __construct(private GetType $getType, private MigrationRepository $migrations) {}

    /**
     * @throws TypeNotFound
     * @throws MigrationNotFound
     */
    public function __invoke(TypeName $type, MigrationId $id): Migration
    {
        ($this->getType)($type);

        return $this->migrations->find($type, $id) ?? throw MigrationNotFound::of($type, $id);
    }
}
