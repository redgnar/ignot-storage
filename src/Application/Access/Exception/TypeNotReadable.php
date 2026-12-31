<?php

declare(strict_types=1);

namespace App\Application\Access\Exception;

use App\Application\Access\RefusalReason;
use App\Domain\Access\ProfileName;
use App\Domain\Types\TypeName;

/** Another token would not help: the profile has to be changed. */
final class TypeNotReadable extends \RuntimeException implements AccessRefusal
{
    public readonly RefusalReason $reason;

    private function __construct(string $message, public readonly ProfileName $profile)
    {
        parent::__construct($message);
        $this->reason = RefusalReason::TypeNotReadable;
    }

    public static function named(TypeName $type, ProfileName $profile): self
    {
        return new self(\sprintf('The type "%s" cannot be read with this profile: it shows none of the fields, or its filter or a rule for a field does not fit the type.', $type->value), $profile);
    }
}
