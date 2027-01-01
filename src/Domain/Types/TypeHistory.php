<?php

declare(strict_types=1);

namespace App\Domain\Types;

use App\Domain\Objects\ChangeNumber;
use App\Domain\Types\Change\FieldSuccession;

/**
 * Every version of a type.
 *
 * @implements \IteratorAggregate<int, VersionBeginning>
 */
final readonly class TypeHistory implements \IteratorAggregate
{
    /** @var non-empty-list<VersionBeginning> */
    private array $versions;

    /** @param VersionBeginning ...$later in their order */
    public function __construct(VersionBeginning $first, VersionBeginning ...$later)
    {
        $this->versions = [$first, ...array_values($later)];
    }

    public function newest(): TypeVersion
    {
        return $this->versions[\count($this->versions) - 1]->version;
    }

    /** The one that an object was written by. */
    public function at(ChangeNumber $change): TypeVersion
    {
        foreach (array_reverse($this->versions) as $one) {
            if ($one->after === null || $one->after->value < $change->value) {
                return $one->version;
            }
        }

        throw new \LogicException('No change was made before the first version.');
    }

    /** What has become of the fields of a version until now. Within a major version all of them stay where they are. */
    public function successionFrom(MajorVersion $major): FieldSuccession
    {
        $became = new FieldSuccession();

        foreach ($this->versions as $one) {
            if ($one->version->major->value > $major->value) {
                $became = $became->followedBy($one->became);
            }
        }

        return $became;
    }

    /** @return \ArrayIterator<int, VersionBeginning> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->versions);
    }
}
