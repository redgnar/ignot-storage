<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\ObjectRevision;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\MajorVersion;

/** A revision as somebody sees it. */
final readonly class SeenRevision
{
    /**
     * @param MajorVersion $major the version its content is of
     * @param Fields|null $fields what they see of the version its content is of, null when that is nothing
     * @param bool $hasMigrated whether there is also what a migration made of the content
     */
    public function __construct(public ObjectRevision $revision, public MajorVersion $major, public ?Fields $fields, public bool $hasMigrated) {}
}
