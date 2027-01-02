<?php

declare(strict_types=1);

namespace App\Application\Definitions;

/** A file of a directory, as somebody sent it. Nothing of it is checked yet. */
final readonly class SentFile
{
    public function __construct(public DefinitionPath $path, public DefinitionJson $definition) {}
}
