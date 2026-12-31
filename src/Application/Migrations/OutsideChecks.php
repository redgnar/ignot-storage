<?php

declare(strict_types=1);

namespace App\Application\Migrations;

use App\Application\Objects\ObjectView;
use App\Application\Objects\Port\ObjectSnapshot;
use App\Application\Objects\Port\ReferenceTargets;
use App\Domain\Files\Exception\FileNotAccepted;
use App\Domain\Files\Exception\FileTooLarge;
use App\Domain\Files\FileId;
use App\Domain\Files\FileIds;
use App\Domain\Files\ObjectFile;
use App\Domain\Files\ObjectFiles;
use App\Domain\Files\StoredFiles;
use App\Domain\Migrations\MigratedObject;
use App\Domain\Migrations\MigrationPlan;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Objects\ObjectReference;
use App\Domain\Objects\ObjectReferences;
use App\Domain\Types\Change\PlacedFields;
use App\Domain\Types\Field\FileField;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Type;
use Ingot\Error\MappingError;

/** What the content of an object alone does not say: whether new references lead anywhere, and whether its files are within narrower limits. */
final readonly class OutsideChecks
{
    private const int FILES_AT_ONCE = 10_000;

    public function __construct(private ReferenceTargets $targets) {}

    /**
     * @param array<string, ObjectView> $views what the objects were, by their ids
     * @param array<string, MigratedObject> $migrated what became of them
     */
    public function __invoke(Type $type, MigrationPlan $plan, ObjectSnapshot $snapshot, array $views, array $migrated): OutsideFindings
    {
        $findings = new OutsideFindings();
        $references = $files = [];

        foreach ($migrated as $id => $object) {
            if ($object->content !== null) {
                foreach (self::newReferences($plan, $views[$id], ObjectReferences::in($plan->new->fields, $object->content)) as $reference) {
                    $references[$reference->to->value][] = [$id, $reference];
                }

                foreach (ObjectFiles::in($plan->new->fields, $object->content) as $file) {
                    $files[] = [$id, $file];
                }
            }
        }

        $this->checkTargets($references, $findings);
        self::checkFiles($type, $plan, $snapshot, $files, $findings);

        return $findings;
    }

    /**
     * What the object pointed at before is there, because nothing is deleted while something points at it.
     *
     * @return list<ObjectReference>
     */
    private static function newReferences(MigrationPlan $plan, ObjectView $view, ObjectReferences $references): array
    {
        $before = [];

        foreach (ObjectReferences::in($plan->former->fields, $view->content) as $reference) {
            $before[$reference->to->value . ' ' . $reference->id->value] = true;
        }

        return array_values(array_filter(iterator_to_array($references), static fn(ObjectReference $one): bool => !isset($before[$one->to->value . ' ' . $one->id->value])));
    }

    /** @param array<string, non-empty-list<array{string, ObjectReference}>> $references by the name of the type they point at */
    private function checkTargets(array $references, OutsideFindings $findings): void
    {
        foreach ($references as $same) {
            $there = $this->targets->there($same[0][1]->to, new ObjectIds(...array_map(static fn(array $one): ObjectId => $one[1]->id, $same)));

            foreach ($same as [$id, $reference]) {
                if (!$there->has($reference->id)) {
                    $findings->add($id, new MappingError($reference->at, 'object.no_such_target', \sprintf('There is no object of the type "%s" with this id.', $reference->to->value)));
                }
            }
        }
    }

    /** @param list<array{string, ObjectFile}> $files */
    private static function checkFiles(Type $type, MigrationPlan $plan, ObjectSnapshot $snapshot, array $files, OutsideFindings $findings): void
    {
        $narrowed = $stored = [];

        foreach (PlacedFields::of($plan->new->fields) as $path => $placed) {
            $field = $placed->field instanceof ListField ? $placed->field->of : $placed->field;

            if ($field instanceof FileField && $plan->casts($placed->path)) {
                $narrowed[$path] = $field;
            }
        }

        $files = array_filter($files, static fn(array $one): bool => isset($narrowed[$one[1]->field->value]));

        foreach (array_chunk($files, self::FILES_AT_ONCE) as $some) {
            array_push($stored, ...$snapshot->files($type, new FileIds(...array_map(static fn(array $one): FileId => $one[1]->id, $some))));
        }

        $stored = new StoredFiles(...$stored);

        foreach ($files as [$id, $file]) {
            $facts = $stored->of($file->id)?->facts;

            try {
                if ($facts !== null) {
                    $narrowed[$file->field->value]->check($facts, $facts->mediaType);
                }
            } catch (FileTooLarge|FileNotAccepted $refusal) {
                $findings->add($id, new MappingError($file->at, 'migration.file_not_allowed', $refusal->getMessage()));
            }
        }
    }
}
