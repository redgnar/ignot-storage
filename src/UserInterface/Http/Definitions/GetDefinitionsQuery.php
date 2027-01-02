<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Definitions;

use App\Application\Definitions\DefinitionsCursor;
use App\Application\PageSize;
use App\Domain\Types\TypeName;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class GetDefinitionsQuery
{
    public function __construct(
        #[Assert\Range(min: 1, max: PageSize::MAX)]
        public int $limit = 50,
        #[Assert\Regex('/' . DefinitionsCursor::PATTERN . '/D')]
        #[Assert\Regex('/^types.*' . TypeName::VERSION_PATTERN . '/', message: 'The name of a type cannot contain a version.', htmlPattern: DefinitionsCursor::PATTERN, match: false)]
        public ?string $cursor = null,
    ) {}
}
