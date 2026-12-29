<?php

declare(strict_types=1);

namespace App\Application\Objects;

enum AuditedOperation: string
{
    case Create = 'create';
    case Update = 'update';
    case Restore = 'restore';
}
