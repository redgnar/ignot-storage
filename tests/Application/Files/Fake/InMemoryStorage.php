<?php

declare(strict_types=1);

namespace App\Tests\Application\Files\Fake;

use App\Application\Files\FileContent;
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

    /** @var (\Closure(): void)|null what happens while the bytes are on their way */
    public ?\Closure $meanwhile = null;

    public function put(TypeName $type, FileId $id, LocalFile $content): void
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }

        if ($this->meanwhile !== null) {
            ($this->meanwhile)();
        }

        $this->puts[] = \sprintf('%s/%s %s', $type->value, $id->value, $content->path);
    }

    public function read(TypeName $type, FileId $id): FileContent
    {
        foreach (array_reverse($this->puts) as $put) {
            [$place, $content] = explode(' ', $put, 2);

            if ($place === $type->value . '/' . $id->value) {
                $stream = fopen('php://memory', 'r+');
                \assert($stream !== false);
                fwrite($stream, $content);
                rewind($stream);

                return new FileContent($stream);
            }
        }

        throw new \RuntimeException('There are no such bytes.');
    }
}
