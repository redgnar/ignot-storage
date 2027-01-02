<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectKey;
use Ingot\Error\MappingError;

/** Why one object cannot have its former content again. */
final readonly class RestoreFinding
{
    /**
     * @param MappingError $error at its place in the content
     * @param ObjectId|null $holder the object that has a value
     */
    public function __construct(public ObjectKey $key, public MappingError $error, public ?ObjectId $holder = null) {}
}
