<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Access;

use App\Application\PageSize;
use App\Domain\Access\ProfileName;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class ListProfilesQuery
{
    public function __construct(
        #[Assert\Range(min: 1, max: PageSize::MAX)]
        public int $limit = 50,
        #[Assert\Length(max: ProfileName::MAX_LENGTH)]
        #[Assert\Regex('/' . ProfileName::PATTERN . '/D')]
        public ?string $cursor = null,
    ) {}
}
