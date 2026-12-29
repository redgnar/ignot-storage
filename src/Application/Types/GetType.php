<?php

declare(strict_types=1);

namespace App\Application\Types;

use App\Application\Types\Exception\TypeNotFound;
use App\Domain\Types\Type;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeRepository;

final readonly class GetType
{
    public function __construct(private TypeRepository $types) {}

    /** @throws TypeNotFound also for a type that is not active yet */
    public function __invoke(TypeName $name): Type
    {
        $type = $this->types->find($name);

        return $type?->isActive() === true ? $type : throw TypeNotFound::named($name->value);
    }
}
