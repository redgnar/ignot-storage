<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class RestoreRevisionQuery
{
    public function __construct(
        #[Assert\Choice(choices: ['deleted'])]
        public ?string $with = null,
    ) {}
}
