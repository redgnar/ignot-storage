<?php

declare(strict_types=1);

namespace App\Application\Definitions\Document;

/** The files of a directory in one document. What is in them is taken out before, and judged file by file. */
final readonly class DefinitionsDocument
{
    /**
     * @param array<array-key, string> $types by the names of the files
     * @param array<array-key, string> $profiles by the names of the files
     * @param array<array-key, array<array-key, string>> $migrations by the types, and then by the names of the files
     */
    public function __construct(public array $types = [], public array $profiles = [], public array $migrations = []) {}
}
