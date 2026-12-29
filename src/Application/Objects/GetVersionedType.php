<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Exception\TypeNotVersioned;
use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\GetType;
use App\Domain\Types\Type;
use App\Domain\Types\TypeName;

final readonly class GetVersionedType
{
    public function __construct(private GetType $getType) {}

    /**
     * @throws TypeNotFound
     * @throws TypeNotVersioned
     */
    public function __invoke(TypeName $name): Type
    {
        $type = ($this->getType)($name);

        return $type->definition->versioned ? $type : throw TypeNotVersioned::named($name);
    }
}
