<?php

declare(strict_types=1);

namespace ContractRegister\Store;

use Symfony\Component\Uid\UuidV7;

final readonly class ObjectId
{
    public string $value;

    public function __construct(string $value)
    {
        $this->value = new UuidV7($value)->toRfc4122();
    }
}
