<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use App\Application\Objects\RevisionContent;
use OpenApi\Attributes as OA;

final readonly class RevisionQuery
{
    public function __construct(
        public string $select = '',
        #[OA\Property(type: 'string', enum: ['written', 'migrated'])]
        public RevisionContent $content = RevisionContent::AsWritten,
    ) {}
}
