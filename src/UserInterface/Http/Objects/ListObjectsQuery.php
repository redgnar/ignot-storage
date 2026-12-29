<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use App\Application\PageSize;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class ListObjectsQuery
{
    public function __construct(
        public string $fields = '',
        public string $filter = '',
        public string $sort = '',
        #[Assert\Range(min: 1, max: PageSize::MAX)]
        public int $limit = 50,
        public string $cursor = '',
    ) {}
}
