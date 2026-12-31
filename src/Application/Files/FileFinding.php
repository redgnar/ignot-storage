<?php

declare(strict_types=1);

namespace App\Application\Files;

use App\Domain\Files\StoredFile;
use App\Domain\Types\TypeName;

final readonly class FileFinding
{
    /**
     * @param string $path in the storage
     * @param StoredFile|null $file null when nothing is known about the bytes
     */
    private function __construct(public FileProblem $problem, public string $path, public ?StoredFile $file) {}

    public static function about(FileProblem $problem, TypeName $type, StoredFile $file): self
    {
        return new self($problem, $type->value . '/' . $file->id->value, $file);
    }

    public static function unknown(string $path): self
    {
        return new self(FileProblem::BytesWithoutRow, $path, null);
    }
}
