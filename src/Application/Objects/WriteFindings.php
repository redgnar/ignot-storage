<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\ObjectContentParser;
use Ingot\Error\ErrorReport;
use Ingot\JsonPointer;

/**
 * Everything that is wrong with several writes, as far as it was found.
 *
 * @implements \IteratorAggregate<int, WriteFinding>
 */
final class WriteFindings implements \Countable, \IteratorAggregate
{
    /** @var list<WriteFinding> */
    private array $findings = [];

    public function add(WriteFinding ...$findings): void
    {
        $this->findings = \array_slice([...$this->findings, ...array_values($findings)], 0, ObjectContentParser::MAX_FINDINGS);
    }

    /** @param JsonPointer $at of the content they are about */
    public function addReport(JsonPointer $at, ErrorReport $report): void
    {
        foreach ($report->errors as $error) {
            $this->add(new WriteFinding($at->join($error->pointer), $error->code, $error->message, false));
        }
    }

    public function isFull(): bool
    {
        return \count($this->findings) === ObjectContentParser::MAX_FINDINGS;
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
