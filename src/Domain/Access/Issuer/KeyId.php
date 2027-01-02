<?php

declare(strict_types=1);

namespace App\Domain\Access\Issuer;

use Ingot\Attribute\Transparent;

/** The "kid" by which a token says which key it is signed with. */
#[Transparent]
final readonly class KeyId extends TokenWord {}
