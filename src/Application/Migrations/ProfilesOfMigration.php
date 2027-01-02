<?php

declare(strict_types=1);

namespace App\Application\Migrations;

use App\Application\Access\AffectedProfiles;
use App\Application\Access\FindAffectedProfiles;
use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\GetType;
use App\Domain\Migrations\FormulaReader;
use App\Domain\Migrations\Migration;
use App\Domain\Migrations\MigrationPlan;
use App\Domain\Migrations\MigrationRepository;
use App\Domain\Migrations\MigrationState;
use App\Domain\Types\Change\FieldBeginnings;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\TypeRepository;

/** What a migration does to the access profiles as they are now, so one that was corrected is not named any more. */
final readonly class ProfilesOfMigration
{
    public function __construct(private GetType $getType, private MigrationRepository $migrations, private FormulaReader $formulas, private TypeRepository $types, private FindAffectedProfiles $affectedProfiles) {}

    /**
     * @return AffectedProfiles none of a migration that was abandoned, or that another one has followed
     *
     * @throws TypeNotFound
     */
    public function __invoke(Migration $migration): AffectedProfiles
    {
        $type = ($this->getType)($migration->type);

        if ($type->migration?->value === $migration->id->value) {
            $plan = MigrationPlan::of($type->definition, $this->migrations->requestOf($migration), $this->formulas);

            return ($this->affectedProfiles)($plan->former, $plan->new, $plan->succession(), $type->beginnings, $type->beginningsAfter($plan->new, $plan->succession()));
        }

        return $migration->state === MigrationState::Switched && $type->version->major->value === $migration->to()->value
            ? ($this->affectedProfiles)($this->types->definitionIn($type, $migration->from), $type->definition, $this->types->history($type)->successionFrom($migration->from->major), self::before($migration, $type->beginnings), $type->beginnings)
            : new AffectedProfiles();
    }

    private static function before(Migration $migration, FieldBeginnings $now): FieldBeginnings
    {
        return new FieldBeginnings(array_filter(iterator_to_array($now), static fn(MajorVersion $one): bool => $one->value < $migration->to()->value));
    }
}
