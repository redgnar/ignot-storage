<?php

declare(strict_types=1);

namespace App\Application\Objects\Filter;

use App\Application\Objects\LocatedField;
use App\Domain\Access\ParameterName;
use App\Domain\Types\Exception\ValueNotValid;

/** A comparison with a value that is given later. */
final readonly class ParameterUse
{
    /** @param LocatedField|null $field null for the id of the object */
    public function __construct(public ParameterName $parameter, private ?LocatedField $field) {}

    public function path(): string
    {
        return $this->field?->path() ?? FilterParser::ID;
    }

    /** @throws ValueNotValid when it can never be compared with the value */
    public function check(mixed $json): void
    {
        if ($this->field === null) {
            FilterParser::id($json);
        } else {
            $this->field->read($json);
        }
    }
}
