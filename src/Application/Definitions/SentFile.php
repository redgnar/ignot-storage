<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use Ingot\Error\MappingError;

/** A file of a directory, as somebody sent it. Nothing of it is checked yet. */
final readonly class SentFile
{
    /** @param MappingError|null $wrong why the definition is not what was sent */
    public function __construct(public DefinitionPath $path, public DefinitionJson $definition, public ?MappingError $wrong = null) {}
}
