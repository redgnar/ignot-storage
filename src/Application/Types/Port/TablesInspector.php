<?php

declare(strict_types=1);

namespace App\Application\Types\Port;

use App\Application\Types\TablesFindings;
use App\Application\Types\TypeNames;
use App\Domain\Migrations\Migrations;
use App\Domain\Types\Type;
use App\Domain\Types\TypeName;

interface TablesInspector
{
    /** Of every type, also of one that has tables and no definition, by name. */
    public function names(): TypeNames;

    /**
     * The same with all tables as they are now, read in one go, for whoever looks at many types.
     * A type that is changed meanwhile can look wrong: look again at what has findings.
     */
    public function together(): self;

    /**
     * What the tables have in another way than the definition, except for what a change or a migration leaves on purpose.
     *
     * @param Type|null $type null when there is no such type
     */
    public function inspect(TypeName $name, ?Type $type, Migrations $migrations): TablesFindings;
}
