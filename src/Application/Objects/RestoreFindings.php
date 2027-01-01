<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\ObjectContentParser;
use App\Domain\Objects\ObjectKey;
use Ingot\Error\ErrorReport;

/** @implements \IteratorAggregate<int, RestoreFinding> */
final class RestoreFindings implements \Countable, \IteratorAggregate
{
    /** @var list<RestoreFinding> */
    private array $findings = [];

    public function add(RestoreFinding $finding): void
    {
        if (\count($this->findings) < ObjectContentParser::MAX_FINDINGS) {
            $this->findings[] = $finding;
        }
    }

    public function addReport(ObjectKey $key, ErrorReport $report): void
    {
        foreach ($report->errors as $error) {
            $this->add(new RestoreFinding($key, $error));
        }
    }

    public function count(): int
    {
        return \count($this->findings);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->findings);
    }
}
