<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Domain\Objects\ObjectId;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\TypeName;
use Ingot\Attribute\Name as Key;

/** The one file a token opens. Such a token ends sooner, because it is sent in an address. */
final readonly class FileScope
{
    public const int USUAL_LIFETIME = 60;
    public const int MAX_LIFETIME = 300;

    public function __construct(
        public TypeName $type,
        #[Key('id')]
        public ObjectId $object,
        public FieldPath $file,
    ) {}

    public function allows(TokenLifetime $lifetime): bool
    {
        return $lifetime->seconds <= self::MAX_LIFETIME;
    }
}
