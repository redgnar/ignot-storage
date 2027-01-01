<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Which changes belong to one deletion';
    }

    public function isTransactional(): bool
    {
        return !$this->platform instanceof AbstractMySQLPlatform;
    }

    public function up(Schema $schema): void
    {
        foreach ($schema->getTables() as $present) {
            $objects = $present->getObjectName()->getUnqualifiedName()->getValue();

            // A list field can be called "objects" too, and its table names a version.
            if (preg_match('/^data_(.+)_objects$/D', $objects, $found) !== 1 || preg_match('/_v\d+$/D', $found[1]) === 1) {
                continue;
            }

            $name = \sprintf('data_%s_deletions', $found[1]);

            // MariaDB keeps what was made before an interruption.
            if ($schema->hasTable($name)) {
                continue;
            }

            $table = $schema->createTable($name);
            $table->addColumn('object_id', 'guid');
            $table->addColumn('rev', 'integer');
            $table->addColumn('deletion_id', 'guid');
            $table->addColumn('owner_type', 'string', ['length' => 24, 'notnull' => false]);
            $table->addColumn('owner_id', 'guid', ['notnull' => false]);
            $table->addColumn('types', 'text', ['notnull' => false]);
            $table->setPrimaryKey(['object_id', 'rev', 'deletion_id']);
            $table->addIndex(['deletion_id', 'object_id'], 'ix1_' . $name);
            $table->addForeignKeyConstraint($objects, ['object_id'], ['id'], [], 'fk_' . $name);
        }
    }
}
