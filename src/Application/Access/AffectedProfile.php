<?php

declare(strict_types=1);

namespace App\Application\Access;

use App\Domain\Access\ProfileName;
use App\Domain\Access\WidenedFields;
use Ingot\Error\ErrorReport;

/** A profile that a change of a type does something to. */
final readonly class AffectedProfile
{
    /**
     * @param ErrorReport $findings why it opens nothing of the type any more, each with its place in the document of the profile
     * @param WidenedFields $shown what it begins to show, nothing when it opens nothing
     * @param ErrorReport $unwritable why it can write less than before, nothing when it opens nothing
     */
    public function __construct(public ProfileName $name, public ErrorReport $findings, public WidenedFields $shown, public ErrorReport $unwritable) {}

    public function isAffected(): bool
    {
        return !$this->findings->isEmpty() || \count($this->shown) > 0 || !$this->unwritable->isEmpty();
    }
}
