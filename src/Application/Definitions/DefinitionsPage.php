<?php

declare(strict_types=1);

namespace App\Application\Definitions;

final readonly class DefinitionsPage
{
    /** @param DefinitionsCursor|null $next null on the last page */
    public function __construct(public StoredDefinitions $definitions, public ?DefinitionsCursor $next) {}
}
