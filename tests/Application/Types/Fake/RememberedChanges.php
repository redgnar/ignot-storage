<?php

declare(strict_types=1);

namespace App\Tests\Application\Types\Fake;

use App\Application\Types\DefinitionChange;
use App\Application\Types\Port\DefinitionJournal;
use App\Domain\Access\ProfileName;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Types\TypeName;

final class RememberedChanges implements DefinitionJournal
{
    /** @var list<string> */
    public array $lines = [];

    public function tell(DefinitionChange $change, TypeName|ProfileName $of, ?CallerIdentity $by): void
    {
        $this->lines[] = \sprintf('%s %s %s', $change->value, $of->value, $by->value ?? 'null');
    }
}
