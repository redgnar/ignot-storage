<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use App\Application\PageSize;
use App\Domain\Types\TypeName;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class ListFollowedTypesQuery
{
    public function __construct(
        #[Assert\Range(min: 1, max: PageSize::MAX)]
        public int $limit = PageSize::MAX,
        #[Assert\Length(max: TypeName::MAX_LENGTH)]
        #[Assert\Regex('/' . TypeName::PATTERN . '/D')]
        #[Assert\Regex('/' . TypeName::VERSION_PATTERN . '/', message: 'The name of a type cannot contain a version.', htmlPattern: TypeName::PATTERN, match: false)]
        public ?string $cursor = null,
    ) {}
}
