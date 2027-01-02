<?php

declare(strict_types=1);

namespace App\Domain\Access\Issuer;

use Ingot\Attribute\Transparent;

#[Transparent]
final readonly class ClaimName extends TokenWord {}
