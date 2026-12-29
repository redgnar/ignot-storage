<?php

declare(strict_types=1);

namespace App\Domain\Types\Document;

use App\Domain\Types\Field\TextMaxLength;
use Ingot\Attribute\Name as Key;

/** A field of any kind, with the members of them all. */
final readonly class FieldDocument
{
    /** @param list<string> $options */
    public function __construct(
        public string $name,
        public string $kind,
        public string $classification,
        public string $description,
        public ?bool $required = null,
        public bool $filterable = false,
        #[Key('max_length')]
        public int $maxLength = TextMaxLength::MAX,
        public ?int $precision = null,
        public ?int $scale = null,
        public array $options = [],
    ) {}
}
