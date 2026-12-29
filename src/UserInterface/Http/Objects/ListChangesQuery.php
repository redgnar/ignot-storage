<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use App\Application\PageSize;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class ListChangesQuery
{
    public function __construct(
        #[Assert\Range(min: 0)]
        public int $after = 0,
        #[Assert\Range(min: 1, max: PageSize::MAX)]
        public int $limit = PageSize::MAX,
    ) {}
}
