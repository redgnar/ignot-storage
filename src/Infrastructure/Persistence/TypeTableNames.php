<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Domain\Types\Exception\NameNotValid;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Lookup;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeName;
use App\Domain\Types\UniqueFields;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;

final class TypeTableNames
{
    /** The column with the place of an entry in its list, counted from 0. No field can have such a name. */
    public const string POSITION = '_position';

    /** Before the name of a searchable field: the column with its text folded. No field can have such a name. */
    public const string FOLDED = '_folded_';

    /** What the tables of all versions of a type end with. */
    public const array SHARED = ['objects', 'changes', 'revisions', 'migrated', 'owners', 'files', 'rejected', 'deletions'];

    /** One row for each object, whatever version its type is in. */
    public static function objects(TypeName $type): string
    {
        return \sprintf('data_%s_objects', $type->value);
    }

    /** As objects(), to lock some of them by their ids: MariaDB also locks the rows it passes on a way of its own. */
    public static function lockable(TypeName $type, AbstractPlatform $platform): string
    {
        return self::objects($type) . ($platform instanceof AbstractMySQLPlatform ? ' FORCE INDEX (PRIMARY)' : '');
    }

    public static function changes(TypeName $type): string
    {
        return \sprintf('data_%s_changes', $type->value);
    }

    public static function revisions(TypeName $type): string
    {
        return \sprintf('data_%s_revisions', $type->value);
    }

    /** What a migration made of the content of a revision, when the object was changed after it. Only a type with revisions that was migrated has it. */
    public static function migrated(TypeName $type): string
    {
        return \sprintf('data_%s_migrated', $type->value);
    }

    /** What the deleted objects depended on, when the active version has no field for it. Every type that was migrated has it: without revisions an object still has others that depend on it. */
    public static function owners(TypeName $type): string
    {
        return \sprintf('data_%s_owners', $type->value);
    }

    /** What each deletion changed: the objects that went, and those that lost a reference. */
    public static function deletions(TypeName $type): string
    {
        return \sprintf('data_%s_deletions', $type->value);
    }

    public static function hasOwners(MajorVersion $major): bool
    {
        return $major->value > 1;
    }

    public static function hasMigrated(TypeDefinition $definition, MajorVersion $major): bool
    {
        return $definition->versioned && $major->value > 1;
    }

    /** Kept when the version of the type changes. */
    public static function files(TypeName $type): string
    {
        return \sprintf('data_%s_files', $type->value);
    }

    /** The objects that do not pass the migration of a type. */
    public static function rejected(TypeName $type): string
    {
        return \sprintf('data_%s_rejected', $type->value);
    }

    /** The column of the registry with the object that each one depends on. Those of two versions are there side by side while a type is migrated. */
    public static function owner(MajorVersion $major): string
    {
        return $major->value === 1 ? 'owner_id' : \sprintf('owner_v%d_id', $major->value);
    }

    public static function data(TypeName $type, MajorVersion $major): string
    {
        return \sprintf('data_%s_v%d', $type->value, $major->value);
    }

    /** Of a structure, with one row for each object, also for one without it, or of a list, with one for each entry. */
    public static function part(TypeName $type, MajorVersion $major, FieldName $part): string
    {
        return self::data($type, $major) . '_' . $part->value;
    }

    public static function folded(FieldName $field): string
    {
        return self::FOLDED . $field->value;
    }

    public static function isFolded(string $column): bool
    {
        return str_starts_with($column, self::FOLDED);
    }

    /** The field a column of a data table belongs to. */
    public static function fieldOf(string $column): FieldName
    {
        return new FieldName(self::isFolded($column) ? substr($column, \strlen(self::FOLDED)) : $column);
    }

    /** No table can have such a name. PostgreSQL keeps the names of both in one place, and cuts them at 63 bytes. */
    public static function index(string $table, int $number): string
    {
        return \sprintf('ix%d_%s', $number, $table);
    }

    /** Named after its fields, so that a change of the other lookups leaves it alone. */
    public static function lookup(string $table, Lookup $lookup): string
    {
        return self::afterFields('lk', $lookup->fields(), $table);
    }

    public static function unique(string $table, UniqueFields $fields): string
    {
        return self::afterFields('uq', $fields, $table);
    }

    /** @param iterable<FieldName> $fields */
    private static function afterFields(string $kind, iterable $fields, string $table): string
    {
        $names = [];

        foreach ($fields as $name) {
            $names[] = $name->value;
        }

        return \sprintf('%s%s_%s', $kind, hash('xxh64', implode(',', $names)), $table);
    }

    public static function isUnique(string $index): bool
    {
        return str_starts_with($index, 'uq');
    }

    /** One that is not has a number, which may be that of another field. */
    public static function isNamedAfterItsFields(string $index): bool
    {
        return self::isOfALookup($index) || self::isUnique($index);
    }

    public static function isOfALookup(string $index): bool
    {
        return str_starts_with($index, 'lk');
    }

    /** Of a field, a lookup, unique fields or the store itself, and not the primary key. */
    public static function isAnIndex(string $name): bool
    {
        return preg_match('/^(ix\d+|(lk|uq)[0-9a-f]+)_/', $name) === 1;
    }

    public static function foreignKey(string $table): string
    {
        return 'fk_' . $table;
    }

    /** @return array{string, string}|null the type a table is of, and which it is: the number of a version, or what all versions share */
    public static function parse(string $table): ?array
    {
        if (preg_match('/^data_(.+?)_v(\d+)(_.+)?$/D', $table, $found) !== 1 && preg_match('/^data_(.+)_(' . implode('|', self::SHARED) . ')$/D', $table, $found) !== 1) {
            return null;
        }

        try {
            return [new TypeName($found[1])->value, $found[2]];
        } catch (NameNotValid) {
            return null;
        }
    }
}
