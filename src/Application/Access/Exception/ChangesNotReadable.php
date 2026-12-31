<?php

declare(strict_types=1);

namespace App\Application\Access\Exception;

use App\Application\Access\RefusalReason;
use App\Domain\Access\ProfileName;
use App\Domain\Types\TypeName;

final class ChangesNotReadable extends \RuntimeException implements AccessRefusal
{
    public readonly RefusalReason $reason;

    private function __construct(string $message, public readonly ProfileName $profile)
    {
        parent::__construct($message);
        $this->reason = RefusalReason::ChangesNotReadable;
    }

    public static function of(TypeName $type, ProfileName $profile): self
    {
        return new self(\sprintf('The changes of the type "%s" are for a profile that reaches every object of it.', $type->value), $profile);
    }
}
