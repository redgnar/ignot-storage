<?php

declare(strict_types=1);

namespace App\Domain\Files\Exception;

use App\Domain\Types\Field\MediaType;
use App\Domain\Types\Field\MediaTypes;

final class FileNotAccepted extends \DomainException
{
    private function __construct(public readonly string $finding, string $message)
    {
        parent::__construct($message);
    }

    public static function ofType(MediaType $type, MediaTypes $allowed): self
    {
        $names = array_map(static fn(MediaType $one): string => $one->value, iterator_to_array($allowed));

        return new self('file.media_type_not_allowed', \sprintf('The field takes no "%s", only: %s.', $type->value, implode(', ', $names)));
    }

    public static function lookingLike(MediaType $found, MediaType $declared): self
    {
        return new self('file.not_as_declared', \sprintf('The file was sent as "%s", and looks like "%s".', $declared->value, $found->value));
    }
}
