<?php

declare(strict_types=1);

namespace App\Domain\Objects;

use App\Domain\Types\TypeName;

/** One object among those of all types. */
final readonly class ObjectKey
{
    public function __construct(public TypeName $type, public ObjectId $id) {}
}
