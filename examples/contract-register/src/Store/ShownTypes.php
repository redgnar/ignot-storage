<?php

declare(strict_types=1);

namespace ContractRegister\Store;

use Symfony\Contracts\Service\ResetInterface;

/** Asks for each definition once in a request. */
final class ShownTypes implements ResetInterface
{
    /** @var array<string, ShownType> */
    private array $types = [];

    public function __construct(private readonly StoreReader $store) {}

    public function of(ObjectType $type): ShownType
    {
        return $this->types[$type->value] ??= $this->store->shown($type);
    }

    public function reset(): void
    {
        $this->types = [];
    }
}
