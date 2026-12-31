<?php

declare(strict_types=1);

namespace App\Application\Access;

use App\Application\Objects\Filter\ObjectFilter;
use App\Application\Types\TypeNames;
use App\Domain\Types\Type;
use App\Domain\Types\TypeName;

/** A type, and which of its objects are there for who reads. Every port that reads objects asks for it. */
final readonly class VisibleType
{
    /**
     * @param ObjectFilter|null $rows the condition every visible object meets, null when all of them are
     * @param TypeNames|null $known the types that exist for who reads, null when all of them do
     */
    public function __construct(public Type $type, public ?ObjectFilter $rows, public ?TypeNames $known) {}

    /** For writes, which no profile limits. */
    public static function everything(Type $type): self
    {
        return new self($type, null, null);
    }

    public function knows(TypeName $type): bool
    {
        return $this->known === null || $this->known->has($type);
    }
}
