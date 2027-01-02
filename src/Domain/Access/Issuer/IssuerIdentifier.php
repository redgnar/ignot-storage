<?php

declare(strict_types=1);

namespace App\Domain\Access\Issuer;

use Ingot\Attribute\Transparent;

/** What an issuer calls itself: the "iss" of its tokens. */
#[Transparent]
final readonly class IssuerIdentifier extends TokenWord {}
