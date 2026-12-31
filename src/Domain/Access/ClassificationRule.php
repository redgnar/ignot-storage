<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Domain\Types\Field\Classification;

final readonly class ClassificationRule
{
    public function __construct(public Classification $classification, public Visibility $visibility) {}
}
