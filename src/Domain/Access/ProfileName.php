<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Domain\Types\Name;
use Ingot\Attribute\Transparent;

#[Transparent]
final readonly class ProfileName extends Name {}
