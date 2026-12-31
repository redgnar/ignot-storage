<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Door;

/** Which of the two services this process is. Each has a port of its own, so a caller cannot choose. */
enum Door: string
{
    case Public = 'public';
    case Management = 'management';

    /** The defaults of a route that both doors answer. */
    public const array BOTH = [self::DEFAULT => 'public'];

    /** The defaults of a route that only the management door answers. */
    public const array MANAGEMENT_ONLY = [self::DEFAULT => 'management'];

    public const string DEFAULT = '_door';

    /** A forgotten setting closes something instead of opening it. */
    public static function fromSetting(string $door): self
    {
        return $door === '' ? self::Public : self::tryFrom($door) ?? throw new \InvalidArgumentException('DOOR is "public" or "management".');
    }

    /** @param mixed $belongsTo what the route says */
    public function answers(mixed $belongsTo): bool
    {
        return $this === self::Management || $belongsTo === self::Public->value;
    }
}
