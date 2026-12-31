<?php

declare(strict_types=1);

namespace ContractRegister\Store;

interface WhoReads
{
    public function current(): Reading;
}
