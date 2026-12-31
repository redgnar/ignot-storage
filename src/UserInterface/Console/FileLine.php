<?php

declare(strict_types=1);

namespace App\UserInterface\Console;

use App\Domain\Files\StoredFile;
use Symfony\Component\Console\Formatter\OutputFormatter;

/** What an operator needs to find out whose file it is, without its name, which can be personal. */
final class FileLine
{
    public static function of(string $path, StoredFile $file): string
    {
        return OutputFormatter::escape(\sprintf(
            '%s: field %s, %d bytes, uploaded by %s at %s',
            $path,
            $file->field->value,
            $file->facts->size->value,
            $file->uploaded->by->value,
            $file->uploaded->at->format(\DATE_ATOM),
        ));
    }
}
