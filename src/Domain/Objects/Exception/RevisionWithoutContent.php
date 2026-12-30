<?php

declare(strict_types=1);

namespace App\Domain\Objects\Exception;

use App\Domain\Objects\RevisionNumber;

final class RevisionWithoutContent extends \DomainException
{
    public static function of(RevisionNumber $revision): self
    {
        return new self(\sprintf('Revision %d has no content to restore: it is a deletion, or the object was erased.', $revision->value));
    }
}
