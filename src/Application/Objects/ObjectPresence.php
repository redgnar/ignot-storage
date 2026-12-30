<?php

declare(strict_types=1);

namespace App\Application\Objects;

enum ObjectPresence
{
    case Never;
    case There;
    case Deleted;
}
