<?php

declare(strict_types=1);

namespace App\Application\Objects;

/** What a request does with an object that has a value which another object of the request is to get. */
enum HolderState
{
    case KeepsIt;
    case GivesItUpLater;
    case WantsItToo;
}
