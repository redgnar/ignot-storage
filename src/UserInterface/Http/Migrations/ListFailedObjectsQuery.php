<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Migrations;

use App\Application\PageSize;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class ListFailedObjectsQuery
{
    public function __construct(
        #[Assert\Range(min: 1, max: PageSize::MAX)]
        public int $limit = 50,
        #[Assert\Regex('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D')]
        public ?string $cursor = null,
    ) {}
}
