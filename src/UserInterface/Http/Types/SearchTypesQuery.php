<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Types;

use App\Application\Types\PageSize;
use App\Domain\Types\TypeName;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class SearchTypesQuery
{
    public function __construct(
        #[Assert\Length(max: 200)]
        #[Assert\Regex('/^[^\x00]*$/D', message: 'This value contains a NUL character.')]
        public string $search = '',
        #[Assert\Range(min: 1, max: PageSize::MAX)]
        public int $limit = 50,
        #[Assert\Length(max: TypeName::MAX_LENGTH)]
        #[Assert\Regex('/' . TypeName::PATTERN . '/D')]
        #[Assert\Regex('/' . TypeName::VERSION_PATTERN . '/', message: 'The name of a type cannot contain a version.', htmlPattern: TypeName::PATTERN, match: false)]
        public ?string $cursor = null,
    ) {}
}
