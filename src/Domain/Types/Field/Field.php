<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use App\Domain\Types\Description;
use Ingot\Attribute\Discriminator;

#[Discriminator('kind', map: self::KINDS)]
abstract class Field
{
    /** @var array<string, class-string<SimpleField>> */
    public const array SIMPLE_KINDS = [
        'text' => TextField::class,
        'integer' => IntegerField::class,
        'decimal' => DecimalField::class,
        'date' => DateField::class,
        'datetime' => DateTimeField::class,
        'boolean' => BooleanField::class,
        'choice' => ChoiceField::class,
        'external_address' => ExternalAddressField::class,
    ];

    /** @var array<string, class-string<self>> */
    public const array KINDS = self::SIMPLE_KINDS + ['structure' => StructureField::class];

    public function __construct(
        public readonly FieldName $name,
        public readonly Classification $classification,
        public readonly Description $description,
        public readonly bool $required = false,
    ) {}
}
