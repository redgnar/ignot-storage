<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\ObjectId;
use Ingot\Error\MappingError;
use Ingot\JsonPointer;

/** Another object has the same values in fields that are unique together. */
final readonly class TakenValue
{
    public function __construct(public UniqueCheck $check, public ObjectId $holder) {}

    /** At the first of the fields, in the content of the object. */
    public function finding(): MappingError
    {
        return new MappingError(
            JsonPointer::fromSegments([$this->check->fields->first()->value]),
            'object.value_taken',
            \sprintf('The object "%s" has the same %s.', $this->holder->value, UniqueCheck::named($this->check->fields))
                . ($this->check->isOfAnotherDefinition ? ' That is refused because of a change of the type that is not finished.' : ''),
        );
    }
}
