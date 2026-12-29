<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use App\Domain\Types\Description;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Value\FieldValue;
use Ingot\Attribute\Discriminator;
use Ingot\Error\MappingFailed;
use Ingot\Tree\JsonNode;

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

    /**
     * @throws MappingFailed when it is not the JSON type of this kind
     * @throws ValueNotValid when the field does not allow the value
     */
    abstract public function read(JsonNode $json): FieldValue;

    /** The longest value, for a kind whose values are text of a limited length. */
    public function characters(): int
    {
        return 0;
    }
}
