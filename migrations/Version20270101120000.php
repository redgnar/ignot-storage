<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'What lists compare, and how long they take';
    }

    public function isTransactional(): bool
    {
        return !$this->platform instanceof AbstractMySQLPlatform;
    }

    public function up(Schema $schema): void
    {
        // No foreign key: a count would lock the row of its type.
        $shapes = $schema->createTable('list_shapes');
        $shapes->addColumn('type_id', 'guid');
        $shapes->addColumn('major', 'integer');
        $shapes->addColumn('hash', 'string', ['length' => 64]);
        $shapes->addColumn('shape', 'text');
        $shapes->addColumn('calls', 'bigint');
        $shapes->addColumn('total', 'bigint');
        $shapes->addColumn('longest', 'bigint');
        $shapes->addColumn('logarithms', 'float');
        $shapes->addColumn('first_at', 'datetime_immutable');
        $shapes->addColumn('last_at', 'datetime_immutable');
        $shapes->addColumn('weight', 'bigint');
        $shapes->setPrimaryKey(['type_id', 'major', 'hash']);

        $counts = $schema->createTable('list_counts');
        $counts->addColumn('type_id', 'guid');
        $counts->addColumn('major', 'integer');
        $counts->addColumn('since', 'datetime_immutable');
        $counts->addColumn('left_out_at', 'datetime_immutable', ['notnull' => false]);
        $counts->setPrimaryKey(['type_id', 'major']);
    }
}
