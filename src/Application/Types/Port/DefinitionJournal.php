<?php

declare(strict_types=1);

namespace App\Application\Types\Port;

use App\Application\Types\DefinitionChange;
use App\Domain\Access\ProfileName;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Types\TypeName;

/** Told after a change is kept. It never makes a change fail. */
interface DefinitionJournal
{
    /** @param CallerIdentity|null $by null when nobody said who they are */
    public function tell(DefinitionChange $change, TypeName|ProfileName $of, ?CallerIdentity $by): void;
}
