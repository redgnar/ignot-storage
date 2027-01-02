<?php

declare(strict_types=1);

namespace App\Application\Definitions;

/** Each has a directory of this name. */
enum DefinitionKind: string
{
    case Type = 'types';
    case Profile = 'profiles';
    /** What a type goes through, each file in a directory of the type. */
    case Migration = 'migrations';
}
