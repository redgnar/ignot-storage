<?php

declare(strict_types=1);

namespace App\Application\Files;

use App\Domain\Files\FileIds;
use App\Domain\Objects\ChangedObject;
use Ingot\Error\ErrorReport;

/** What came of the wish of an object to have the files its content names. */
final readonly class FileClaim
{
    /**
     * @param FileIds $named all of them
     * @param FileIds $new those that no object had before
     */
    public function __construct(public ChangedObject $object, public FileIds $named, public FileIds $new, public ErrorReport $findings) {}
}
