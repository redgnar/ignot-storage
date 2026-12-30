<?php

declare(strict_types=1);

namespace App\Domain\Objects;

use App\Domain\Types\TypeName;

final readonly class ObjectKeys
{
    /** @var array<string, true> */
    private array $keys;

    public function __construct(ObjectKey ...$keys)
    {
        $known = [];

        foreach ($keys as $key) {
            $known[self::text($key->type, $key->id)] = true;
        }

        $this->keys = $known;
    }

    public function has(TypeName $type, ObjectId $id): bool
    {
        return isset($this->keys[self::text($type, $id)]);
    }

    private static function text(TypeName $type, ObjectId $id): string
    {
        return $type->value . ' ' . $id->value;
    }
}
