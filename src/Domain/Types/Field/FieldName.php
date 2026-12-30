<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use App\Domain\Types\Name;
use Ingot\Attribute\Transparent;

#[Transparent]
final readonly class FieldName extends Name
{
    /** Columns of a generated table that are not fields. */
    private const array STORE_COLUMNS = ['id', 'parent_id', 'owner_id', 'archived_at', 'archive_rule'];

    /** Names a database keeps for itself, even quoted: PostgreSQL first, then MariaDB. */
    private const array DATABASE_COLUMNS = [
        'xmin', 'xmax', 'cmin', 'cmax', 'ctid', 'tableoid',
        'db_row_id', 'db_trx_id', 'db_roll_ptr', 'fts_doc_id',
    ];

    /** Words of the expression language: a field of that name could never be filtered on. */
    private const array EXPRESSION_WORDS = ['and', 'or', 'xor', 'not', 'in', 'contains', 'matches', 'starts', 'ends', 'true', 'false', 'null'];

    public static function isReserved(string $value): bool
    {
        // PostgreSQL keeps the name of a primary key, <table>_pkey, among those of the tables.
        return $value === 'pkey' || str_ends_with($value, '_pkey')
            || \in_array($value, [...self::STORE_COLUMNS, ...self::DATABASE_COLUMNS, ...self::EXPRESSION_WORDS], true);
    }
}
