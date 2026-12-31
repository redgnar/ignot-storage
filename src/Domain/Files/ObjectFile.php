<?php

declare(strict_types=1);

namespace App\Domain\Files;

use App\Domain\Types\Field\FieldPath;
use Ingot\JsonPointer;

/** A file that the content of an object names. */
final readonly class ObjectFile
{
    /** @param JsonPointer $at where it is in the content */
    public function __construct(public FileId $id, public FieldPath $field, public JsonPointer $at) {}
}
