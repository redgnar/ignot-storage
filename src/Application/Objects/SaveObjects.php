<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Files\ClaimFiles;
use App\Application\Files\FileClaim;
use App\Domain\Files\FileRepository;
use App\Domain\Objects\ChangedObjects;
use App\Domain\Objects\ObjectKey;
use App\Domain\Objects\ObjectKeys;
use App\Domain\Objects\ObjectRepository;

/** Saves several objects together, as one that is saved alone. Both steps belong in one transaction. */
final readonly class SaveObjects
{
    public function __construct(private ObjectRepository $objects, private CheckReferences $checkReferences, private ClaimFiles $claimFiles, private FileRepository $files) {}

    /**
     * @param ChangedObjects $written those with a new content
     * @param ObjectKeys $gone what is deleted together with them
     */
    public function check(ChangedObjects $written, ObjectKeys $gone = new ObjectKeys()): CheckedObjects
    {
        $references = ($this->checkReferences)($written, $gone);
        $files = ($this->claimFiles)($written);
        $claimed = array_map(static fn(FileClaim $claim): ObjectFinding => new ObjectFinding(new ObjectKey($claim->object->type->definition->name, $claim->object->id), $claim->findings), iterator_to_array($files, false));

        return new CheckedObjects($references->with(new ObjectFindings(...$claimed)), $files);
    }

    /** @param ChangedObjects $objects those that were checked and all others, in the order they are saved */
    public function save(CheckedObjects $checked, ChangedObjects $objects): void
    {
        if (!$checked->findings->areNone()) {
            throw new \LogicException('What its content names is not there.');
        }

        foreach ($checked->files as $claim) {
            [$type, $object] = [$claim->object->type, $claim->object->object()];

            // Without revisions nothing can bring back a file that is not named any more.
            if ($object !== null && !$claim->object->isNew && !$type->definition->versioned) {
                $this->files->remove($type, $this->files->named($type, $object->id)->without($claim->named), $object->changed->at);
            }
        }

        $this->objects->saveAll($objects);

        // Only now is there an object they can belong to.
        foreach ($checked->files as $claim) {
            $this->files->give($claim->object->type, $claim->new, $claim->object->id);
        }
    }
}
