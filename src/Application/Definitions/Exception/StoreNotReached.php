<?php

declare(strict_types=1);

namespace App\Application\Definitions\Exception;

use App\Application\Definitions\StoreAddress;

final class StoreNotReached extends \RuntimeException
{
    public static function at(StoreAddress $address, \Throwable $reason): self
    {
        return new self(\sprintf('The store at %s does not answer: %s', $address->value, $reason->getMessage()), previous: $reason);
    }
}
