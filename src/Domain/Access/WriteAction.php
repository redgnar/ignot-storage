<?php

declare(strict_types=1);

namespace App\Domain\Access;

/** What can be done with an object. */
enum WriteAction: string
{
    case Create = 'create';

    case Change = 'change';

    case Delete = 'delete';
}
