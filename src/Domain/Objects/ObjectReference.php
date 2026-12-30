<?php

declare(strict_types=1);

namespace App\Domain\Objects;

use App\Domain\Types\TypeName;
use Ingot\JsonPointer;

final readonly class ObjectReference
{
    /** @param JsonPointer $at where it is in the content that holds it */
    public function __construct(public TypeName $to, public ObjectId $id, public JsonPointer $at) {}
}
