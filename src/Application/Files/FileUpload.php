<?php

declare(strict_types=1);

namespace App\Application\Files;

use App\Domain\Files\FileName;
use App\Domain\Types\Field\MediaType;

/** A file as it was sent. */
final readonly class FileUpload
{
    public function __construct(public FileName $name, public MediaType $mediaType, public LocalFile $content) {}
}
