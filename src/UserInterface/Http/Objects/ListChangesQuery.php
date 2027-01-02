<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use App\Application\Objects\ChangePosition;
use App\Application\PageSize;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class ListChangesQuery
{
    public const string LATEST = 'latest';

    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Regex('/^(' . self::LATEST . '|0|' . ChangePosition::PATTERN . ')$/D')]
        public string $after = '0',
        #[Assert\Range(min: 1, max: PageSize::MAX)]
        public int $limit = PageSize::MAX,
        public string $select = '',
    ) {}
}
