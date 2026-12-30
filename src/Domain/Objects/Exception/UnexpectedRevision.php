<?php

declare(strict_types=1);

namespace App\Domain\Objects\Exception;

use App\Domain\Objects\ExpectedRevision;
use App\Domain\Objects\RevisionNumber;

final class UnexpectedRevision extends \RuntimeException
{
    public static function of(ExpectedRevision $expected, ?RevisionNumber $actual): self
    {
        return new self($actual === null
            ? \sprintf('Revision %d was expected, and there is no such object.', $expected->value)
            : \sprintf('Revision %d was expected, and the object is at revision %d.', $expected->value, $actual->value));
    }
}
