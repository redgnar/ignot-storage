<?php

declare(strict_types=1);

namespace App\Tests\Application\Files\Fake;

use App\Application\Files\FileContent;
use App\Application\Files\LocalFile;
use App\Application\Files\Port\FileStorage;
use App\Application\Files\StoragePlace;
use App\Domain\Files\FileId;
use App\Domain\Types\TypeName;

/** Keeps where the bytes came from in the place of the bytes. */
final class InMemoryStorage implements FileStorage
{
    /** @var list<string> */
    public array $puts = [];

    public ?\RuntimeException $failure = null;

    /** @var (\Closure(): void)|null what happens while the bytes are on their way, or being removed */
    public ?\Closure $meanwhile = null;

    /** @var (\Closure(): void)|null what happens right after somebody looked whether bytes are there */
    public ?\Closure $afterLooking = null;

    /** @var array<string, StoragePlace> */
    public array $places = [];

    /** @var array<string, string> */
    private array $bytes = [];

    public function put(TypeName $type, FileId $id, LocalFile $content): void
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }

        if ($this->meanwhile !== null) {
            ($this->meanwhile)();
        }

        $place = self::place($type, $id);
        $this->puts[] = $place . ' ' . $content->path;
        $this->bytes[$place] = $content->path;
        $this->places[$place] = new StoragePlace($place, new \DateTimeImmutable('2026-12-29'), $type, $id);
    }

    public function read(TypeName $type, FileId $id): FileContent
    {
        $stream = fopen('php://memory', 'r+');
        \assert($stream !== false);
        fwrite($stream, $this->bytes[self::place($type, $id)] ?? throw new \RuntimeException('There are no such bytes.'));
        rewind($stream);

        return new FileContent($stream);
    }

    public function has(TypeName $type, FileId $id): bool
    {
        $has = isset($this->places[self::place($type, $id)]);

        if ($this->afterLooking !== null) {
            ($this->afterLooking)();
        }

        return $has;
    }

    public function remove(TypeName $type, FileId $id): void
    {
        if ($this->meanwhile !== null) {
            ($this->meanwhile)();
        }

        if ($this->failure !== null) {
            throw $this->failure;
        }

        unset($this->bytes[self::place($type, $id)], $this->places[self::place($type, $id)]);
    }

    public function places(): iterable
    {
        yield from array_values($this->places);
    }

    private static function place(TypeName $type, FileId $id): string
    {
        return $type->value . '/' . $id->value;
    }
}
