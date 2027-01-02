<?php

declare(strict_types=1);

namespace App\Domain\Access\Issuer\Document;

use App\Domain\Access\GivenValue;
use App\Domain\Access\Issuer\ClaimName;
use App\Domain\Access\Issuer\ValueSource;
use App\Domain\Access\ParameterName;
use App\Domain\Types\Exception\ValueNotValid;

/** One of the two. */
final readonly class ValueSourceDocument
{
    /** @param mixed $fixed one value, as a parameter of a request for a token */
    public function __construct(
        public mixed $fixed = null,
        public ?ClaimName $claim = null,
    ) {}

    public function saysOneThing(): bool
    {
        return $this->claim === null ? \is_scalar($this->fixed) : $this->fixed === null;
    }

    public function of(ParameterName $parameter): ValueSource
    {
        return match (true) {
            $this->claim !== null && $this->fixed === null => new ValueSource($parameter, $this->claim),
            $this->claim === null && \is_scalar($this->fixed) => new ValueSource($parameter, new GivenValue($parameter, $this->fixed)),
            default => throw new ValueNotValid('A value is "fixed" or comes from a "claim".'),
        };
    }
}
