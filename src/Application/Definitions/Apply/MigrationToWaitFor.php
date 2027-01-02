<?php

declare(strict_types=1);

namespace App\Application\Definitions\Apply;

use App\Application\Definitions\Exception\MigrationStopped;
use App\Application\Definitions\Port\RemoteStore;
use App\Domain\Migrations\MigrationId;
use App\Domain\Types\TypeName;

final readonly class MigrationToWaitFor implements StepToDo
{
    public function __construct(public TypeName $name, private MigrationId $id) {}

    public function doIn(RemoteStore $store): \Generator
    {
        do {
            $found = $store->migration($this->name, $this->id);

            if ($found->hasStopped()) {
                throw MigrationStopped::of($found);
            }

            yield $found;
        } while (!$found->isSwitched());
    }
}
