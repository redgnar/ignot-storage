<?php

declare(strict_types=1);

namespace App\Application\Objects;

use Ingot\JsonPointer;

/** Why one of several writes is refused. */
final readonly class WriteFinding
{
    /**
     * @param JsonPointer $at where it is in the request
     * @param bool $isOfTheStore whether the request is right, and only what is stored is in its way
     * @param FieldReferrers|null $referrers what points at an object that is to be deleted
     */
    public function __construct(
        public JsonPointer $at,
        public string $code,
        public string $message,
        public bool $isOfTheStore,
        public ?FieldReferrers $referrers = null,
    ) {}
}
