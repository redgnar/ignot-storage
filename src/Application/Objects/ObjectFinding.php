<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\ObjectKey;
use Ingot\Error\ErrorReport;

/** What is wrong with the content of one object, at its places there. */
final readonly class ObjectFinding
{
    public function __construct(public ObjectKey $key, public ErrorReport $report) {}
}
