<?php

declare(strict_types=1);

namespace App\Application\Definitions\Exception;

use App\Application\Definitions\DefinitionPath;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;

final class DirectoryNotUsable extends \RuntimeException
{
    public static function at(string $path, string $reason): self
    {
        return new self(\sprintf('%s: %s', $path, $reason));
    }

    public static function notValid(DefinitionPath $path, ErrorReport $findings): self
    {
        return self::at($path->value, implode(' ', array_map(static fn(MappingError $one): string => trim($one->pointer->toString() . ' ' . $one->message), $findings->errors)));
    }
}
