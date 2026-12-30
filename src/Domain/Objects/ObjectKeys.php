<?php

declare(strict_types=1);

namespace App\Domain\Objects;

use App\Domain\Types\TypeName;

final readonly class ObjectKeys
{
    /** @var array<string, array<string, ObjectKey>> by type and id */
    private array $keys;

    public function __construct(ObjectKey ...$keys)
    {
        $known = [];

        foreach ($keys as $key) {
            $known[$key->type->value][$key->id->value] = $key;
        }

        $this->keys = $known;
    }

    public function has(TypeName $type, ObjectId $id): bool
    {
        return isset($this->keys[$type->value][$id->value]);
    }
}
