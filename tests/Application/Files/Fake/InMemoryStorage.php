<?php

declare(strict_types=1);

namespace App\Tests\Application\Files\Fake;

use App\Application\Files\LocalFile;
use App\Application\Files\Port\FileStorage;
use App\Domain\Files\FileId;
use App\Domain\Types\TypeName;

/** Keeps where the bytes came from in the place of the bytes. */
final class InMemoryStorage implements FileStorage
{
    /** @var list<string> */
    public array $puts = [];

    public ?\RuntimeException $failure = null;

    public function put(TypeName $type, FileId $id, LocalFile $content): void
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }

        $this->puts[] = \sprintf('%s/%s %s', $type->value, $id->value, $content->path);
    }
}
