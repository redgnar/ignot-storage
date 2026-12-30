<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Domain\Types\Field\FieldName;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\TypeName;

final class TypeTableNames
{
    /** One row for each object, whatever version its type is in. */
    public static function objects(TypeName $type): string
    {
        return \sprintf('data_%s_objects', $type->value);
    }

    public static function changes(TypeName $type): string
    {
        return \sprintf('data_%s_changes', $type->value);
    }

    public static function revisions(TypeName $type): string
    {
        return \sprintf('data_%s_revisions', $type->value);
    }

    public static function data(TypeName $type, MajorVersion $major): string
    {
        return \sprintf('data_%s_v%d', $type->value, $major->value);
    }

    /** One row for each object, also for one without the structure. */
    public static function structure(TypeName $type, MajorVersion $major, FieldName $structure): string
    {
        return self::data($type, $major) . '_' . $structure->value;
    }

    /** No table can have such a name. PostgreSQL keeps the names of both in one place, and cuts them at 63 bytes. */
    public static function index(string $table, int $number): string
    {
        return \sprintf('ix%d_%s', $number, $table);
    }

    public static function foreignKey(string $table): string
    {
        return 'fk_' . $table;
    }
}
