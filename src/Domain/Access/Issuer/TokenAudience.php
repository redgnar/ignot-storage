<?php

declare(strict_types=1);

namespace App\Domain\Access\Issuer;

use Ingot\Attribute\Transparent;

/** What an issuer calls this store: the "aud" of its tokens. */
#[Transparent]
final readonly class TokenAudience extends TokenWord {}
