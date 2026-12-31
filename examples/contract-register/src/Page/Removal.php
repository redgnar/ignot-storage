<?php

declare(strict_types=1);

namespace ContractRegister\Page;

enum Removal: string
{
    case Delete = 'delete';
    case Erase = 'erase';

    public const string PATTERN = 'delete|erase';
}
