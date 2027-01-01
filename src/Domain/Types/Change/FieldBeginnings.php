<?php

declare(strict_types=1);

namespace App\Domain\Types\Change;

use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\MajorVersion;

/**
 * Since which major version each field of a type has been the same one at its place.
 *
 * @implements \IteratorAggregate<string, MajorVersion>
 */
final readonly class FieldBeginnings implements \IteratorAggregate
{
    /** @param array<string, MajorVersion> $later by the paths of the fields. The rest have been there since the first version, as far as anybody could know them. */
    public function __construct(private array $later = []) {}

    public function of(FieldPath $field): MajorVersion
    {
        return $this->later[$field->value] ?? new MajorVersion(1);
    }

    /**
     * @param FieldSuccession $became what the former fields have become
     * @param MajorVersion $major the one that has the new fields
     */
    public function following(Fields $former, FieldSuccession $became, Fields $new, MajorVersion $major): self
    {
        $before = PlacedFields::of($former);
        $later = [];

        foreach (PlacedFields::of($new) as $path => $placed) {
            $stayed = $before->at($placed->path) !== null && $became->of($placed->path)?->value === $path;
            $beginning = $stayed ? $this->of($placed->path) : $major;

            if ($beginning->value > 1) {
                $later[$path] = $beginning;
            }
        }

        return new self($later);
    }

    /** @return \ArrayIterator<string, MajorVersion> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->later);
    }
}
