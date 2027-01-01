<?php

declare(strict_types=1);

namespace ContractRegister\Store;

/** Each is a file in profiles/. */
enum ReadingProfile: string
{
    case Everything = 'register_reader';
    case UnitStaff = 'unit_staff';
    case Auditor = 'auditor';

    public function label(): string
    {
        return match ($this) {
            self::Everything => 'the whole register, and changing it',
            self::UnitStaff => 'my unit, with personal data partly masked',
            self::Auditor => 'every unit, without personal data',
        };
    }

    /** Only then can what was read be written back. */
    public function showsEverything(): bool
    {
        return $this === self::Everything;
    }
}
