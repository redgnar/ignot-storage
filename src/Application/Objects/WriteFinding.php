<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\ObjectId;
use Ingot\JsonPointer;

/** Why one of several writes is refused. */
final readonly class WriteFinding
{
    /**
     * @param JsonPointer $at where it is in the request
     * @param bool $isOfTheStore whether the request is right, and only what is stored is in its way
     * @param FieldReferrers|null $referrers what points at an object that is to be deleted
     * @param ObjectId|null $holder the object that has a value
     */
    public function __construct(
        public JsonPointer $at,
        public string $code,
        public string $message,
        public bool $isOfTheStore,
        public ?FieldReferrers $referrers = null,
        public ?ObjectId $holder = null,
    ) {}
}
