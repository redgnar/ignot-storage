<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\ChangeNumber;
use App\Domain\Objects\StoreMark;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\MajorVersion;

/** How far a reader of changes got, and in which store and version of the type it is true. */
final readonly class ChangePosition
{
    /** The number alone is what was given out at first. */
    public const string PATTERN = '(?:(?:(' . StoreMark::PATTERN . ')\.)?v([1-9][0-9]{0,8})\.)?([1-9][0-9]{0,18})';

    /**
     * @param StoreMark|null $mark null when the store had none
     * @param MajorVersion|null $version null when it does not say
     */
    public function __construct(public ?StoreMark $mark, public ?MajorVersion $version, public ChangeNumber $number) {}

    /** @throws ValueNotValid */
    public static function read(string $text): self
    {
        if (preg_match('/^' . self::PATTERN . '$/D', $text, $parts) !== 1) {
            throw new ValueNotValid('That is no "last" of an answer.');
        }

        return new self($parts[1] === '' ? null : new StoreMark($parts[1]), $parts[2] === '' ? null : new MajorVersion((int) $parts[2]), new ChangeNumber((int) $parts[3]));
    }

    public function toString(): string
    {
        return ($this->mark === null ? '' : $this->mark->value . '.') . ($this->version === null ? '' : 'v' . $this->version->value . '.') . $this->number->value;
    }
}
