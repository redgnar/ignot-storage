<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Selection\Selection;
use App\Domain\Files\FileId;
use App\Domain\Files\StoredFiles;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Type;
use Ingot\JsonPointer;

/** An object with what was selected of it and of those it is connected with. */
final class ShownObject
{
    /** @var array<string, self> by where the reference is in the content */
    private array $opened = [];

    /** @var array<string, ShownDependents> by the name of their type */
    private array $dependents = [];

    private StoredFiles $files;

    /** @var \WeakReference<self>|null a worker would keep two objects that hold each other after the answer */
    private readonly ?\WeakReference $from;

    /** @param self|null $from the object it was reached from */
    public function __construct(public readonly ObjectView $view, public readonly Selection $selection, ?self $from = null)
    {
        $this->files = new StoredFiles();
        $this->from = $from === null ? null : \WeakReference::create($from);
    }

    /** Whether it is the object, or was reached from it. */
    public function comesFrom(Type $type, ObjectId $id): bool
    {
        return ($this->view->id->value === $id->value && $this->selection->type->id->value === $type->id->value) || $this->from?->get()?->comesFrom($type, $id) === true;
    }

    public function open(JsonPointer $at, self $target): void
    {
        $this->opened[$at->toString()] = $target;
    }

    public function addDependents(Type $type, ShownDependents $dependents): void
    {
        $this->dependents[$type->definition->name->value] = $dependents;
    }

    /** @return self|null null when the reference stays an id */
    public function openedAt(JsonPointer $at): ?self
    {
        return $this->opened[$at->toString()] ?? null;
    }

    /** @param StoredFiles $files at least those that something is shown of */
    public function addFiles(StoredFiles $files): void
    {
        $this->files = $files;
    }

    /** @return array<string, string|int>|null null when the file stays an id */
    public function factsAt(JsonPointer $at, FileId $id): ?array
    {
        $file = $this->files->of($id);

        return $file === null ? null : $this->selection->fields->factsAt($at)?->of($file->facts);
    }

    /** @return array<string, ShownDependents> */
    public function dependents(): array
    {
        return $this->dependents;
    }
}
