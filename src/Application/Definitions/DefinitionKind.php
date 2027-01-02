<?php

declare(strict_types=1);

namespace App\Application\Definitions;

/** Each has a directory of this name. */
enum DefinitionKind: string
{
    case Type = 'types';
    case Profile = 'profiles';
}
