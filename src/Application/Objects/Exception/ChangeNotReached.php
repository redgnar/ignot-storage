<?php

declare(strict_types=1);

namespace App\Application\Objects\Exception;

use App\Domain\Objects\ChangeNumber;
use App\Domain\Types\TypeName;

final class ChangeNotReached extends \RuntimeException
{
    public static function of(TypeName $type, ChangeNumber $number, ?ChangeNumber $newest): self
    {
        return new self(\sprintf(
            'The type "%s" is at change %d, and not yet at %d. The number belongs to another store, or to a later state of this one.',
            $type->value,
            $newest->value ?? 0,
            $number->value,
        ));
    }
}
