<?php

declare(strict_types=1);

namespace App\Domain\Access;

/** What is seen of a value. */
enum Visibility: string
{
    case Show = 'show';
    case Mask = 'mask';
    case Hide = 'hide';
}
