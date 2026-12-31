<?php

declare(strict_types=1);

namespace App\Application\Access;

use App\Domain\Access\AccessTokenText;

/** The only time the text of a token is known. */
final readonly class IssuedToken
{
    public function __construct(public AccessTokenText $text, public \DateTimeImmutable $endsAt) {}
}
