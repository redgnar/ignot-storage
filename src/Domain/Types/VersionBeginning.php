<?php

declare(strict_types=1);

namespace App\Domain\Types;

use App\Domain\Objects\ChangeNumber;
use App\Domain\Types\Change\FieldSuccession;

final readonly class VersionBeginning
{
    /**
     * @param ChangeNumber|null $after the last change of an object that was made by the version before, null when there was none
     * @param FieldSuccession $became the fields of the version before
     */
    public function __construct(public TypeVersion $version, public ?ChangeNumber $after, public FieldSuccession $became = new FieldSuccession()) {}
}
