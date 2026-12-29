<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Types;

use App\Domain\Types\Name;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class SearchTypesQuery
{
    public function __construct(
        #[Assert\Length(max: 200)]
        #[Assert\Regex('/^[^\x00]*$/D', message: 'This value contains a NUL character.')]
        public string $search = '',
        #[Assert\Range(min: 1, max: 100)]
        public int $limit = 50,
        #[Assert\Length(max: Name::MAX_LENGTH)]
        #[Assert\Regex('/' . Name::PATTERN . '/D')]
        public ?string $cursor = null,
    ) {}
}
