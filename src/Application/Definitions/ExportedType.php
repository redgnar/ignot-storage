<?php

declare(strict_types=1);

namespace App\Application\Definitions;

/** What is to be written of a type. */
final readonly class ExportedType
{
    /**
     * @param DefinitionJson|null $changed null when the file stays as it is
     * @param bool $leavesLookups whether those of the store are in no file
     * @param bool $keepsLookups whether the file has others than the store
     * @param bool $losesLookups whether those of the file do not go with the fields any more
     */
    public function __construct(public ?DefinitionJson $changed, public bool $leavesLookups, public bool $keepsLookups, public bool $losesLookups) {}
}
