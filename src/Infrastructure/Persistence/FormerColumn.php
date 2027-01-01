<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Objects\Exception\TypeChangedMeanwhile;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\InvalidFieldNameException;

/** The folded column of a field that is not searchable any more goes while others read by the former definition. */
final readonly class FormerColumn
{
    /**
     * @template T
     *
     * @param \Closure(): T $read with a condition on the content of objects
     *
     * @return T
     *
     * @throws TypeChangedMeanwhile
     * @throws DriverException
     */
    public static function mayBeGone(\Closure $read): mixed
    {
        try {
            return $read();
        } catch (DriverException $exception) {
            // DBAL does not know how SQLite says it.
            throw $exception instanceof InvalidFieldNameException || str_contains($exception->getMessage(), 'no such column') ? new TypeChangedMeanwhile($exception) : $exception;
        }
    }
}
