<?php

declare(strict_types=1);

namespace App\Application\Access\Issuer\Exception;

use App\Domain\Access\Issuer\IssuerName;

final class IssuerNotFound extends \RuntimeException
{
    public static function named(IssuerName $name): self
    {
        return new self(\sprintf('There is no issuer "%s".', $name->value));
    }
}
