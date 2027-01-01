<?php

declare(strict_types=1);

namespace App\Application\Files;

use App\Domain\Files\Exception\FileNotAvailable;
use App\Domain\Files\FileIds;
use App\Domain\Files\FileRepository;
use App\Domain\Files\ObjectFiles;
use App\Domain\Files\StoredFiles;
use App\Domain\Objects\ChangedObject;
use App\Domain\Objects\ChangedObjects;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;

final readonly class ClaimFiles
{
    public function __construct(private FileRepository $files) {}

    /**
     * Belongs in the transaction of the write: nobody else can take the files until its end. Of two objects that name
     * a new file the first one gets it.
     *
     * @return FileClaims of the objects whose type has files
     */
    public function __invoke(ChangedObjects $objects): FileClaims
    {
        $byType = $claims = [];

        foreach ($objects as $one) {
            if ($one->type->definition->fields->haveFiles()) {
                $byType[$one->type->definition->name->value][] = $one;
            }
        }

        // One order for every write, so that two of them cannot wait for each other.
        ksort($byType, \SORT_STRING);

        foreach ($byType as $some) {
            array_push($claims, ...$this->ofOneType(...$some));
        }

        return new FileClaims(...$claims);
    }

    /** @return list<FileClaim> */
    private function ofOneType(ChangedObject $first, ChangedObject ...$others): array
    {
        $objects = [$first, ...array_values($others)];
        $named = array_map(static fn(ChangedObject $one): ObjectFiles => ObjectFiles::in($one->type->definition->fields, $one->object()->content ?? throw new \LogicException('A deletion names no files.')), $objects);
        $ids = new FileIds()->with(...array_map(static fn(ObjectFiles $files): FileIds => $files->ids(), $named));
        $files = \count($ids) === 0 ? new StoredFiles() : $this->files->findAll($first->type, $ids);

        return array_map(static fn(ChangedObject $one, ObjectFiles $wanted): FileClaim => self::claim($one, $wanted, $files), $objects, $named);
    }

    private static function claim(ChangedObject $object, ObjectFiles $named, StoredFiles $files): FileClaim
    {
        $new = $findings = [];

        foreach ($named as $one) {
            try {
                $file = $files->of($one->id) ?? throw FileNotAvailable::notThere($one->id);

                if ($file->giveTo($object->id, $one->field)) {
                    $new[] = $one->id;
                }
            } catch (FileNotAvailable $refusal) {
                $findings[] = new MappingError($one->at, $refusal->finding, $refusal->getMessage(), $one->id->value);
            }
        }

        return new FileClaim($object, $named->ids(), new FileIds(...$new), ErrorReport::of(...$findings));
    }
}
