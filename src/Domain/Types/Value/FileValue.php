<?php

declare(strict_types=1);

namespace App\Domain\Types\Value;

use App\Domain\Files\FileId;

final readonly class FileValue extends SimpleValue
{
    public function __construct(public FileId $id)
    {
        parent::__construct($id->value);
    }

    public static function read(string $written): self
    {
        return new self(new FileId($written));
    }
}
