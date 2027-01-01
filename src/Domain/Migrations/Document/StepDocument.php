<?php

declare(strict_types=1);

namespace App\Domain\Migrations\Document;

use App\Domain\Migrations\CastStep;
use App\Domain\Migrations\MoveStep;
use App\Domain\Migrations\RemoveStep;
use App\Domain\Migrations\RenameStep;
use App\Domain\Migrations\SetStep;
use App\Domain\Migrations\Step;

/** One step, under the name of what it does. */
final readonly class StepDocument
{
    public function __construct(
        public ?RenameStep $rename = null,
        public ?MoveStep $move = null,
        public ?SetStep $set = null,
        public ?CastStep $cast = null,
        public ?RemoveStep $remove = null,
    ) {}

    /** @return list<Step> one, unless something is wrong */
    public function steps(): array
    {
        return array_values(array_filter([$this->rename, $this->move, $this->set, $this->cast, $this->remove]));
    }
}
