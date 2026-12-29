<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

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

    public static function audit(TypeName $type): string
    {
        return \sprintf('data_%s_audit', $type->value);
    }

    public static function data(TypeName $type, MajorVersion $major): string
    {
        return \sprintf('data_%s_v%d', $type->value, $major->value);
    }
}
