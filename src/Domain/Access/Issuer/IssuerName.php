<?php

declare(strict_types=1);

namespace App\Domain\Access\Issuer;

use App\Domain\Types\Name;
use Ingot\Attribute\Transparent;

/** Has no colon, so that it can be set apart from who it signs for. */
#[Transparent]
final readonly class IssuerName extends Name {}
