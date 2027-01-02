<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\ObjectKey;
use Ingot\Error\MappingError;

/** An object that is saved among others cannot have a value, because of an object that has it at that moment. */
final readonly class ValueConflict
{
    public function __construct(public ObjectKey $key, public TakenValue $value, private HolderState $state) {}

    /** Whether it could have the value if something else were stored. */
    public function isOfTheStore(): bool
    {
        return $this->state !== HolderState::WantsItToo;
    }

    public function finding(): MappingError
    {
        $finding = $this->value->finding();

        return new MappingError($finding->pointer, $finding->code, $finding->message . match ($this->state) {
            HolderState::KeepsIt => '',
            HolderState::GivesItUpLater => ' It gives that up later in this request.',
            HolderState::WantsItToo => ' Both are in this request.',
        });
    }
}
