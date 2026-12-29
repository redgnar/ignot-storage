<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use App\Domain\Types\Description;
use Ingot\Attribute\Discriminator;

#[Discriminator('kind', map: self::KINDS)]
abstract class Field
{
    /** @var array<string, class-string<self>> */
    public const array KINDS = [
        'text' => TextField::class,
        'integer' => IntegerField::class,
        'decimal' => DecimalField::class,
        'date' => DateField::class,
        'datetime' => DateTimeField::class,
        'boolean' => BooleanField::class,
        'choice' => ChoiceField::class,
        'external_address' => ExternalAddressField::class,
    ];

    public function __construct(
        public readonly FieldName $name,
        public readonly Classification $classification,
        public readonly Description $description,
        public readonly bool $required = false,
        public readonly bool $filterable = false,
    ) {}

    /** The longest value, for a kind whose values are text of a limited length. */
    public function characters(): int
    {
        return 0;
    }
}
