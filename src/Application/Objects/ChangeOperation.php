<?php

declare(strict_types=1);

namespace App\Application\Objects;

enum ChangeOperation: string
{
    case Create = 'create';
    case Update = 'update';
    case Restore = 'restore';
    case Delete = 'delete';
    case Erase = 'erase';
}
