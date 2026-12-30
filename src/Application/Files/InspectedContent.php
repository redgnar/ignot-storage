<?php

declare(strict_types=1);

namespace App\Application\Files;

use App\Domain\Files\FileHash;
use App\Domain\Files\FileSize;
use App\Domain\Types\Field\MediaType;

final readonly class InspectedContent
{
    /** @param MediaType $looksLike a guess, and a vague one for most formats */
    public function __construct(public FileSize $size, public FileHash $hash, public MediaType $looksLike) {}
}
