<?php

declare(strict_types=1);

namespace App\Application\Objects\Exception;

use App\Domain\Objects\ChangeNumber;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\TypeName;

/** Whoever keeps a copy has to begin again. */
final class ChangesNotContinued extends \RuntimeException
{
    private function __construct(public readonly string $finding, string $message)
    {
        parent::__construct($message);
    }

    public static function notReached(TypeName $type, ChangeNumber $number, ?ChangeNumber $newest): self
    {
        return new self('changes.not_reached', \sprintf('The type "%s" is at change %d, and not yet at %d. The number belongs to another store, or to a later state of this one.', $type->value, $newest->value ?? 0, $number->value));
    }

    public static function otherVersion(TypeName $type, MajorVersion $then, MajorVersion $now): self
    {
        return new self('changes.other_version', \sprintf('The type "%s" was at version %d then and is at version %d now, and a migration is not among the changes. Read its objects again.', $type->value, $then->value, $now->value));
    }

    public static function otherStore(): self
    {
        return new self('changes.other_store', 'The store was brought back from a copy since, and gives out the same numbers again. Read the objects again.');
    }
}
