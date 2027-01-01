<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Port\ValueHolders;
use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Type;

/** @implements \IteratorAggregate<int, TakenValue> */
final readonly class TakenValues implements \Countable, \IteratorAggregate
{
    /** @var list<TakenValue> */
    private array $values;

    public function __construct(TakenValue ...$values)
    {
        $this->values = array_values($values);
    }

    /** What others have of the content of one object. */
    public static function find(ValueHolders $holders, Type $type, ObjectId $id, ObjectContent $content, UniqueChecks $checks): self
    {
        $taken = [];

        foreach ($checks as $check) {
            $holder = $holders->holder($type, $id, $content, $check->fields);

            if ($holder !== null) {
                $taken[] = new TakenValue($check, $holder);
            }
        }

        return new self(...$taken);
    }

    public function count(): int
    {
        return \count($this->values);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->values);
    }
}
