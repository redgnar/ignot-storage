<?php

declare(strict_types=1);

namespace App\Application\Migrations;

use App\Domain\Objects\ObjectId;
use Ingot\Error\ErrorReport;

final readonly class FailedObject
{
    /** @param ErrorReport $findings the first ones, at pointers of its new document */
    public function __construct(public ObjectId $id, public ErrorReport $findings) {}
}
