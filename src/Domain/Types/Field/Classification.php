<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use App\Domain\Types\Name;
use Ingot\Attribute\Transparent;

#[Transparent]
final readonly class Classification extends Name {}
