<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class DeleteObjectQuery
{
    /** @param string $erase a text, because an empty value would be read as false and leave what was to be erased */
    public function __construct(
        #[Assert\Choice(choices: ['true', 'false'])]
        public string $erase = 'false',
    ) {}

    public function erases(): bool
    {
        return $this->erase === 'true';
    }
}
