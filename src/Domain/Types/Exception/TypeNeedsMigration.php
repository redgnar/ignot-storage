<?php

declare(strict_types=1);

namespace App\Domain\Types\Exception;

use App\Domain\Types\Change\Differences;
use App\Domain\Types\TypeName;
use Ingot\Error\ErrorReport;

final class TypeNeedsMigration extends \DomainException
{
    private function __construct(string $message, public readonly ErrorReport $findings)
    {
        parent::__construct($message);
    }

    public static function of(TypeName $type, Differences $differences): self
    {
        return new self(\sprintf('The type "%s" cannot be changed like this while its objects stay as they are. Nothing was changed.', $type->value), $differences->findings());
    }
}
