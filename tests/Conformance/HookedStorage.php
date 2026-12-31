<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Files\FileContent;
use App\Application\Files\LocalFile;
use App\Application\Files\Port\FileStorage;
use App\Domain\Files\FileId;
use App\Domain\Types\TypeName;

/** Lets something happen right before or after bytes are removed. */
final class HookedStorage implements FileStorage
{
    /** @var (\Closure(): void)|null */
    public ?\Closure $before = null;

    /** @var (\Closure(): void)|null */
    public ?\Closure $after = null;

    public function __construct(private readonly FileStorage $storage) {}

    public function put(TypeName $type, FileId $id, LocalFile $content): void
    {
        $this->storage->put($type, $id, $content);
    }

    public function read(TypeName $type, FileId $id): FileContent
    {
        return $this->storage->read($type, $id);
    }

    public function has(TypeName $type, FileId $id): bool
    {
        return $this->storage->has($type, $id);
    }

    public function remove(TypeName $type, FileId $id): void
    {
        if ($this->before !== null) {
            ($this->before)();
        }

        $this->storage->remove($type, $id);

        if ($this->after !== null) {
            ($this->after)();
        }
    }

    public function places(): iterable
    {
        return $this->storage->places();
    }
}
