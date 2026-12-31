<?php

declare(strict_types=1);

namespace App\Domain\Types\Document;

final readonly class LookupDocument
{
    /** @param list<string> $equal */
    public function __construct(public array $equal, public ?string $sort = null) {}

    /** @return list<string> */
    public function names(): array
    {
        return [...$this->equal, ...$this->sort === null ? [] : [$this->sort]];
    }
}
