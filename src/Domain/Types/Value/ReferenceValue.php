<?php

declare(strict_types=1);

namespace App\Domain\Types\Value;

use App\Domain\Objects\ObjectId;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\TypeName;

final readonly class ReferenceValue extends SimpleValue
{
    public const int LENGTH = 36;

    public function __construct(public ObjectId $id)
    {
        parent::__construct($id->value);
    }

    /** @param string $written the id, or the address of the object */
    public static function read(string $written, TypeName $to): self
    {
        $address = \sprintf('/objects/%s/', $to->value);

        try {
            return new self(new ObjectId(str_starts_with($written, $address) ? substr($written, \strlen($address)) : $written));
        } catch (ValueNotValid) {
            throw new ValueNotValid(\sprintf('It is the id of an object of the type "%s", which is a UUID of version 7, or its address, %s{id}.', $to->value, $address));
        }
    }
}
