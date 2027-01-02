<?php

declare(strict_types=1);

namespace App\Application\Definitions;

final readonly class ExportedMigrations
{
    /**
     * @param SentFiles $changed those that are new, or whose steps are others
     * @param DefinitionPaths $known what the store went through as the directory says
     */
    public function __construct(public SentFiles $changed, public DefinitionPaths $known) {}
}
