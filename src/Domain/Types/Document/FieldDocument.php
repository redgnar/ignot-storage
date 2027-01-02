<?php

declare(strict_types=1);

namespace App\Domain\Types\Document;

use App\Domain\Types\Field\OnDelete;
use App\Domain\Types\Field\TextMaxLength;
use Ingot\Attribute\Discriminator;
use Ingot\Attribute\Name as Key;

#[Discriminator('kind', map: [
    'text' => FieldWithoutRangeDocument::class,
    'integer' => IntegerFieldDocument::class,
    'decimal' => DecimalFieldDocument::class,
    'date' => DateFieldDocument::class,
    'datetime' => DateTimeFieldDocument::class,
    'boolean' => FieldWithoutRangeDocument::class,
    'choice' => FieldWithoutRangeDocument::class,
    'external_address' => FieldWithoutRangeDocument::class,
    'reference' => FieldWithoutRangeDocument::class,
    'file' => FieldWithoutRangeDocument::class,
    'structure' => FieldWithoutRangeDocument::class,
    'list' => FieldWithoutRangeDocument::class,
])]
abstract class FieldDocument
{
    /**
     * @param list<string> $options
     * @param list<FieldDocument> $fields
     * @param list<string> $mediaTypes
     */
    public function __construct(
        public readonly string $name,
        public readonly string $kind,
        public readonly string $classification,
        public readonly string $description,
        public readonly ?bool $required = null,
        public readonly ?bool $filterable = null,
        #[Key('max_length')]
        public readonly int $maxLength = TextMaxLength::MAX,
        #[Key('min_length')]
        public readonly ?int $minLength = null,
        public readonly array $options = [],
        public readonly array $fields = [],
        public readonly ?FieldDocument $of = null,
        #[Key('max_items')]
        public readonly ?int $maxItems = null,
        public readonly ?string $to = null,
        #[Key('on_delete')]
        public readonly OnDelete $onDelete = OnDelete::Refuse,
        #[Key('media_types')]
        public readonly array $mediaTypes = [],
        #[Key('max_size')]
        public readonly ?int $maxSize = null,
        public readonly ?bool $searchable = null,
        public readonly ?string $deprecated = null,
    ) {}
}
