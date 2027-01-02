<?php

declare(strict_types=1);

namespace App\Application\Access;

use App\Domain\Objects\CallerIdentity;
use App\Domain\Types\Exception\ValueNotValid;

/** An application that may use the management door. */
final readonly class TrustedCaller
{
    /** @param ApplicationName|null $name null where only the network keeps others away */
    public function __construct(private ?ApplicationName $name) {}

    /** @return CallerIdentity|null what it signs with when it says nothing else, null when nobody knows it */
    public function identity(): ?CallerIdentity
    {
        return $this->name === null ? null : new CallerIdentity($this->name->value);
    }

    /** @throws ValueNotValid when the identity belongs to another application */
    public function check(CallerIdentity $identity): void
    {
        if ($this->name !== null && $identity->value !== $this->name->value && !str_starts_with($identity->value, $this->name->value . '/')) {
            throw new ValueNotValid(\sprintf('The identity is the name of the application, "%1$s", or begins with "%1$s/".', $this->name->value));
        }
    }
}
