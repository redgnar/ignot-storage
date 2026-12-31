<?php

declare(strict_types=1);

namespace ContractRegister\Store;

/** Until a migration of the type is over, its objects can only be read. */
final class BeingChanged extends \RuntimeException
{
    public function __construct(ObjectType $type)
    {
        parent::__construct(\sprintf('The fields of every %s are being changed at the moment. Until that is done, which can take some minutes, everything can be read and nothing can be saved. Try it again later.', str_replace('_', ' ', $type->value)));
    }
}
