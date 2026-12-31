<?php

declare(strict_types=1);

namespace App\Domain\Files\Exception;

use App\Domain\Files\FileId;
use App\Domain\Types\Field\FieldPath;

/** An object cannot have the file. */
final class FileNotAvailable extends \DomainException
{
    private function __construct(public readonly string $finding, string $message)
    {
        parent::__construct($message);
    }

    public static function notThere(FileId $id): self
    {
        return new self('object.no_such_file', \sprintf('There is no file "%s", or its upload was not finished.', $id->value));
    }

    public static function ofAnotherField(FileId $id, FieldPath $field): self
    {
        return new self('object.file_of_another_field', \sprintf('The file "%s" was uploaded for the field "%s".', $id->value, $field->value));
    }

    public static function ofAnotherObject(FileId $id): self
    {
        return new self('object.file_of_another_object', \sprintf('The file "%s" belongs to another object.', $id->value));
    }
}
