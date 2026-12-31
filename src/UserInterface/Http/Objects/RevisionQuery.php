<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use App\Application\Objects\RevisionContent;

final readonly class RevisionQuery
{
    public function __construct(public string $select = '', public RevisionContent $content = RevisionContent::AsWritten) {}
}
