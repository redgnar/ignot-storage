<?php

declare(strict_types=1);

namespace ContractRegister\Store;

/** What a token is asked for. */
final readonly class Reading
{
    /** @param string $employee their id, empty for the pages themselves */
    public function __construct(public ReadingProfile $profile, public string $employee = '') {}

    public function actor(): string
    {
        return $this->employee === '' ? 'contract-register' : 'employee/' . $this->employee;
    }
}
