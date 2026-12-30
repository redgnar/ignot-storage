<?php

declare(strict_types=1);

namespace App\Domain\Types\Value;

use App\Domain\Types\Exception\ValueNotValid;

final readonly class ExternalAddressValue extends SimpleValue
{
    public const int MAX_LENGTH = 2048;

    public function __construct(string $address)
    {
        if (preg_match('~^https?://[^\p{Z}\p{Cc}/?#]+([/?#][^\p{Z}\p{Cc}]*)?$~Diu', $address) !== 1 || mb_strlen($address, 'UTF-8') > self::MAX_LENGTH) {
            throw new ValueNotValid(\sprintf('An address starts with http:// or https:// and a host, and has at most %d characters and no spaces.', self::MAX_LENGTH));
        }

        parent::__construct($address);
    }
}
