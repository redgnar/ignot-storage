<?php

declare(strict_types=1);

namespace App\Application\Migrations\Port;

use App\Domain\Types\TypeNames;

/** One transaction that takes a type over from those who write its objects. */
interface DefinitionSwitch
{
    /**
     * @param callable(): void $work may be run again, so it reads what it changes
     *
     * @param-immediately-invoked-callable $work
     */
    public function run(callable $work): void;

    /** Within run(): from here on nobody writes objects of these types until its end. */
    public function close(TypeNames $types): void;
}
