<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use App\Domain\Types\Value\MaskedValue;

/** Stands for a field of which only a part of the value is seen. It is no SimpleField, so nothing can be compared with it. */
final class MaskedField extends Field
{
    /** Characters are code points, as each of the databases counts them. */
    public const int SHOWN_CHARACTERS = 4;

    /** Of a shorter text the shown characters would be more than a half. */
    public const int LEAST_CHARACTERS = 8;

    /** @param MaskedPart|null $part null for what a mask leaves of a field of this kind */
    public function __construct(public readonly Field $field, private readonly ?MaskedPart $part = null)
    {
        parent::__construct($field->name, $field->classification, $field->description, $field->required);
        $this->deprecated = $field->deprecated;
    }

    public function shows(): MaskedPart
    {
        return $this->part ?? match (true) {
            $this->field instanceof TextField => MaskedPart::LastCharacters,
            $this->field instanceof DateField => MaskedPart::Year,
            default => MaskedPart::Nothing,
        };
    }

    /** @param mixed $json a value of the field as it is in a document, which is not kept */
    public function mask(mixed $json): MaskedValue
    {
        if (!\is_string($json)) {
            return new MaskedValue(null);
        }

        return $this->read(match ($this->shows()) {
            MaskedPart::LastCharacters => mb_strlen($json) < self::LEAST_CHARACTERS ? '' : mb_substr($json, -self::SHOWN_CHARACTERS),
            MaskedPart::Year => substr($json, 0, 4),
            MaskedPart::Nothing => '',
        });
    }

    /** @param string $part what is left of a value, empty when nothing is */
    public function read(string $part): MaskedValue
    {
        $pattern = match ($this->shows()) {
            MaskedPart::LastCharacters => '/^(.{' . self::SHOWN_CHARACTERS . '})?$/Dsu',
            MaskedPart::Year => '/^\d{4}$/D',
            MaskedPart::Nothing => '/^$/D',
        };

        if (preg_match($pattern, $part) !== 1) {
            throw new \LogicException(\sprintf('More than a mask is left of the field "%s".', $this->name->value));
        }

        return new MaskedValue($part === '' ? null : ($this->field instanceof TextField ? '…' : '') . $part);
    }
}
