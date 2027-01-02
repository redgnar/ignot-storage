<?php

declare(strict_types=1);

namespace App\Application\Access\Exception;

use App\Application\Access\RefusalReason;
use App\Domain\Access\ProfileName;
use App\Domain\Types\TypeName;

/** Another token would not help: the profile does not allow it. */
final class WriteNotAllowed extends \RuntimeException implements AccessRefusal
{
    public readonly RefusalReason $reason;

    private function __construct(string $message, public readonly ProfileName $profile)
    {
        parent::__construct($message);
        $this->reason = RefusalReason::WriteNotAllowed;
    }

    public static function inType(TypeName $type, ProfileName $profile): self
    {
        return new self(\sprintf('This access token does not allow this with this object of the type "%s".', $type->value), $profile);
    }

    /** What nobody does with a token, whatever their profile says. */
    public static function byAnyone(ProfileName $profile): self
    {
        return new self('This is not done with an access token.', $profile);
    }
}
