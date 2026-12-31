<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Domain\Types\Name;
use Ingot\Attribute\Transparent;

/** What a profile leaves open, and the request for a token gives a value. */
#[Transparent]
final readonly class ParameterName extends Name {}
