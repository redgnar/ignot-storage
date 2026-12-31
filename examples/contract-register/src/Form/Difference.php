<?php

declare(strict_types=1);

namespace ContractRegister\Form;

/** A field somebody else changed while a form was open. */
final readonly class Difference
{
    /** @param bool $typedToo whether it was changed in the form as well, so that somebody has to decide */
    public function __construct(
        public string $field,
        public mixed $before,
        public mixed $theirs,
        public mixed $typed,
        public bool $typedToo,
    ) {}
}
