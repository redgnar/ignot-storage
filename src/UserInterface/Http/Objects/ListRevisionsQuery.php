<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use App\Application\PageSize;
use App\Domain\Objects\RevisionNumber;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class ListRevisionsQuery
{
    public function __construct(
        #[Assert\Range(min: 1, max: PageSize::MAX)]
        public int $limit = 50,
        #[Assert\Range(min: 1, max: RevisionNumber::MAX)]
        public ?int $cursor = null,
    ) {}
}
