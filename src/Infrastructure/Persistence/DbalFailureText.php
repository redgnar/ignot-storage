<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Migrations\Port\FailureText;
use Doctrine\DBAL\Exception\DriverException;

final readonly class DbalFailureText implements FailureText
{
    public function of(\Exception $failure): string
    {
        return self::told($failure);
    }

    public static function told(\Exception $failure): string
    {
        return $failure instanceof DriverException
            ? \sprintf('The database refused a statement with the error %d (SQLSTATE %s).', $failure->getCode(), $failure->getSQLState() ?? 'unknown')
            : $failure->getMessage();
    }
}
