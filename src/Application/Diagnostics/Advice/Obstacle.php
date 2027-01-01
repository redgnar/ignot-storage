<?php

declare(strict_types=1);

namespace App\Application\Diagnostics\Advice;

/** Why no lookup is proposed for a list. */
enum Obstacle: string
{
    case ServedAlready = 'served_already';
    case FewObjects = 'few_objects';
    case InsideAPart = 'inside_a_part';
    case PartOfAText = 'part_of_a_text';
    case NotOneValue = 'not_one_value';
    case RangeInOtherOrder = 'range_in_other_order';
    case TooManyFields = 'too_many_fields';
    case TooLong = 'too_long';
    case NoRoom = 'no_room';
    case Migrating = 'migrating';
}
