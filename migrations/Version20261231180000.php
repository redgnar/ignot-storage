<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261231180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Access profiles and the tokens issued for them';
    }

    public function isTransactional(): bool
    {
        return !$this->platform instanceof AbstractMySQLPlatform;
    }

    public function up(Schema $schema): void
    {
        $profiles = $schema->createTable('profiles');
        $profiles->addColumn('name', 'string', ['length' => 24]);
        $profiles->addColumn('description', 'text');
        $profiles->addColumn('document', 'text');
        $profiles->setPrimaryKey(['name']);

        $tokens = $schema->createTable('access_tokens');
        $tokens->addColumn('hash', 'string', ['length' => 64]);
        $tokens->addColumn('profile', 'string', ['length' => 24]);
        $tokens->addColumn('given', 'text');
        $tokens->addColumn('actor', 'string', ['length' => 200]);
        $tokens->addColumn('only_type', 'string', ['length' => 24, 'notnull' => false]);
        $tokens->addColumn('only_id', 'guid', ['notnull' => false]);
        $tokens->addColumn('only_file', 'string', ['length' => 49, 'notnull' => false]);
        $tokens->addColumn('ends_at', 'datetime_immutable');
        $tokens->setPrimaryKey(['hash']);
        $tokens->addIndex(['profile'], 'access_tokens_profile_idx');
        $tokens->addIndex(['ends_at'], 'access_tokens_ends_at_idx');
        $tokens->addForeignKeyConstraint('profiles', ['profile'], ['name'], ['onDelete' => 'CASCADE'], 'access_tokens_profile_fk');

        // The order of names is the order of bytes, as on the other databases.
        if ($this->platform instanceof PostgreSQLPlatform) {
            $profiles->getColumn('name')->setPlatformOption('collation', 'C');
            $tokens->getColumn('profile')->setPlatformOption('collation', 'C');
        }
    }
}
