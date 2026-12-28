<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use App\Domain\Types\Name;
use Ingot\Attribute\Constraints;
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

    /** Something other than spaces, and no NUL, which PostgreSQL cannot store. */
    public const string DESCRIPTION_PATTERN = '^[^\x00]*[^\s\x00][^\x00]*$';

    public const int MAX_DESCRIPTION_LENGTH = 1000;

    public function __construct(
        #[Constraints(maxLength: Name::MAX_LENGTH, pattern: Name::PATTERN)]
        public readonly string $name,
        #[Constraints(maxLength: Name::MAX_LENGTH, pattern: Name::PATTERN)]
        public readonly string $classification,
        #[Constraints(maxLength: self::MAX_DESCRIPTION_LENGTH, pattern: self::DESCRIPTION_PATTERN)]
        public readonly string $description,
        public readonly bool $required = false,
        public readonly bool $filterable = false,
    ) {}
}
