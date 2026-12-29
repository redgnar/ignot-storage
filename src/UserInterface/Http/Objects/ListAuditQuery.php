<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use App\Application\PageSize;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class ListAuditQuery
{
    public function __construct(
        #[Assert\Range(min: 1, max: PageSize::MAX)]
        public int $limit = 50,
        #[Assert\Range(min: 1)]
        public ?int $cursor = null,
    ) {}
}
