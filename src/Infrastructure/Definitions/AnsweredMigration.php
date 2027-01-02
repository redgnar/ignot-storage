<?php

declare(strict_types=1);

namespace App\Infrastructure\Definitions;

use App\Application\Definitions\Apply\RunningMigration;
use App\Application\Definitions\Apply\TriedMigration;
use App\Application\Definitions\Exception\StoreRefused;
use App\Application\Definitions\ProfileNames;
use App\Application\Migrations\FindingCount;
use App\Application\Migrations\FindingCounts;
use App\Domain\Access\ProfileName;
use App\Domain\Migrations\MigrationId;
use App\Domain\Migrations\MigrationState;
use App\Domain\Types\Exception\NameNotValid;
use App\Domain\Types\TypeName;

/** Reads what a store says of a migration. */
final readonly class AnsweredMigration
{
    /**
     * @throws NameNotValid
     * @throws StoreRefused
     */
    public static function tried(TypeName $type, RemoteAnswer $answer): TriedMigration
    {
        $closed = array_filter($answer->lists('profiles'), static fn(RemoteAnswer $profile): bool => $profile->lists('findings') !== []);

        return new TriedMigration(
            $type,
            $answer->number('looked_at'),
            $answer->is('more'),
            new FindingCounts(...array_map(static fn(RemoteAnswer $one): FindingCount => new FindingCount($one->textOrNull('field') ?? '', $one->text('code'), $one->number('objects')), $answer->lists('findings'))),
            new FindingCounts(...array_map(static fn(RemoteAnswer $one): FindingCount => new FindingCount($one->text('field'), '', $one->number('objects')), $answer->lists('emptied'))),
            new ProfileNames(...array_map(static fn(RemoteAnswer $one): ProfileName => new ProfileName($one->text('name')), array_values($closed))),
        );
    }

    /** @throws StoreRefused */
    public static function running(TypeName $type, MigrationId $id, RemoteAnswer $answer): RunningMigration
    {
        return new RunningMigration(
            $type,
            $id,
            MigrationState::tryFrom($answer->text('state')) ?? throw $answer->another(),
            $answer->number('copied'),
            $answer->numberOrNull('objects'),
            $answer->textOrNull('obstacle'),
        );
    }
}
