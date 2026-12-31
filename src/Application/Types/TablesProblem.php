<?php

declare(strict_types=1);

namespace App\Application\Types;

enum TablesProblem
{
    /** The definition of the type was not finished. */
    case NotDefined;
    case Missing;
    /** Nothing in the definition is for it. */
    case Left;
    case Different;
    /** The database does not use it, or did not look at every row. */
    case Unfinished;
}
