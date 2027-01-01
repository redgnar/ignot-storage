<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class WriteObjectQuery
{
    /** @param string $restore a text, because an empty value would be read as false */
    public function __construct(
        #[Assert\Choice(choices: ['true', 'false'])]
        public string $restore = 'false',
    ) {}

    public function restores(): bool
    {
        return $this->restore === 'true';
    }
}
