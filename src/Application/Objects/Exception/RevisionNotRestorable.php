<?php

declare(strict_types=1);

namespace App\Application\Objects\Exception;

use App\Domain\Objects\RevisionNumber;
use Ingot\Error\ErrorReport;

/** Its content points at objects that are no longer there, or does not fit the type any more. */
final class RevisionNotRestorable extends \RuntimeException
{
    private function __construct(string $message, public readonly ErrorReport $findings)
    {
        parent::__construct($message);
    }

    /**
     * @param ErrorReport $findings each at its place in the content of the revision
     * @param bool $isDeleted whether the object is, and takes no ordinary write
     */
    public static function for(RevisionNumber $revision, ErrorReport $findings, bool $isDeleted): self
    {
        return new self(\sprintf('Revision %d cannot be restored: its content cannot be written as it is. Read it, change what is named here, and write it as the content of the object%s.', $revision->value, $isDeleted ? ' with "restore=true", because the object is deleted' : ''), $findings);
    }
}
