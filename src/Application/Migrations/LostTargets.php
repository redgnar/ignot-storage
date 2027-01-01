<?php

declare(strict_types=1);

namespace App\Application\Migrations;

use App\Application\Objects\ChangeOperation;
use App\Application\Objects\LocatedField;
use App\Application\Objects\PointingField;
use App\Application\Objects\Port\ChangeReader;
use App\Application\Objects\Port\ReferenceTargets;
use App\Application\Objects\Port\ReferrerReader;
use App\Application\PageSize;
use App\Application\Types\GetType;
use App\Domain\Migrations\MigrationPlan;
use App\Domain\Migrations\WatchedChanges;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Field\ReferenceField;
use App\Domain\Types\Type;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeNames;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;
use Ingot\JsonPointer;

/**
 * Finds the copied objects that point at something deleted since. Only a computed reference can: what an object pointed
 * at before is kept there by the tables that are still in use.
 */
final readonly class LostTargets
{
    /** For each field, because one deleted object can have a million that would point at it. */
    private const int NAMED = 1000;

    public function __construct(private GetType $getType, private ChangeReader $changes, private ReferenceTargets $targets, private ReferrerReader $referrers) {}

    /** The other types that objects may start to point at. */
    public static function types(MigrationPlan $plan): TypeNames
    {
        $names = [];

        foreach (self::fields($plan) as [, $field]) {
            // Nobody deletes objects of the type itself meanwhile.
            if ($field->to->value !== $plan->new->name->value) {
                $names[] = $field->to;
            }
        }

        return new TypeNames(...$names);
    }

    public function newest(TypeNames $types): WatchedChanges
    {
        $watched = WatchedChanges::none();

        foreach ($types as $name) {
            $watched = $watched->with($name, $this->changes->newest(($this->getType)($name)));
        }

        return $watched;
    }

    /** @param Type $migrated with the new version */
    public function since(WatchedChanges $watched, Type $migrated, MigrationPlan $plan): FailedObjects
    {
        $failed = [];

        foreach ($watched as $name => $after) {
            $target = ($this->getType)(new TypeName($name));

            do {
                $changes = $this->changes->list($target, new PageSize(PageSize::MAX), $after);
                $deleted = [];

                foreach ($changes as $change) {
                    $after = $change->number;

                    if ($change->operation === ChangeOperation::Delete || $change->operation === ChangeOperation::Erase) {
                        $deleted[$change->id->value] = $change->id;
                    }
                }

                if ($deleted !== []) {
                    $failed += $this->pointingAt($target, new ObjectIds(...array_values($deleted)), $migrated, $plan);
                }
            } while (\count($changes) > PageSize::MAX);
        }

        return new FailedObjects(...array_values($failed));
    }

    /** @return array<string, FailedObject> by their ids */
    private function pointingAt(Type $target, ObjectIds $deleted, Type $migrated, MigrationPlan $plan): array
    {
        // One can have been brought back.
        $back = $this->targets->there($target->definition->name, $deleted);
        $gone = new ObjectIds(...array_values(array_filter(iterator_to_array($deleted, false), static fn(ObjectId $id): bool => !$back->has($id))));
        $failed = [];

        foreach (\count($gone) === 0 ? [] : self::fields($plan) as [$located, $field]) {
            if ($field->to->value === $target->definition->name->value) {
                $finding = new MappingError(JsonPointer::fromSegments(explode('.', $located->path())), 'object.no_such_target', \sprintf('It would point at an object of the type "%s" that was deleted.', $field->to->value));

                foreach ($this->referrers->pointing(new PointingField($migrated, $located, $field->onDelete), $gone, self::NAMED) as $id) {
                    $failed[$id->value] = new FailedObject($id, ErrorReport::of($finding));
                }
            }
        }

        return $failed;
    }

    /** @return list<array{LocatedField, ReferenceField}> the references that are computed */
    private static function fields(MigrationPlan $plan): array
    {
        $fields = [];

        foreach (LocatedField::all($plan->new->fields) as $located) {
            if ($located->field instanceof ReferenceField && $plan->computes(new FieldPath($located->path()))) {
                $fields[] = [$located, $located->field];
            }
        }

        return $fields;
    }
}
