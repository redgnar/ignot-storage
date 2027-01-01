<?php

declare(strict_types=1);

namespace ContractRegister\Tests;

use ContractRegister\Store\Reading;
use ContractRegister\Store\ReadingProfile;
use ContractRegister\Store\WhoReads;

final readonly class ReadsAs implements WhoReads
{
    public function __construct(private Reading $reading = new Reading(ReadingProfile::Everything)) {}

    public function current(): Reading
    {
        return $this->reading;
    }
}
