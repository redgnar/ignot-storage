<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Domain\Types\TypeVersion;

/** One that is over, as it was asked for. */
final readonly class StoredMigration
{
    /**
     * @param TypeVersion $version the one it started from
     * @param DefinitionJson $from the definition of that version
     */
    public function __construct(public TypeVersion $version, public DefinitionJson $from, public DefinitionJson $request) {}
}
