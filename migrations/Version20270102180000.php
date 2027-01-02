<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270102180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Who signs access tokens';
    }

    public function isTransactional(): bool
    {
        return !$this->platform instanceof AbstractMySQLPlatform;
    }

    public function up(Schema $schema): void
    {
        $issuers = $schema->createTable('issuers');
        $issuers->addColumn('name', 'string', ['length' => 24]);
        $issuers->addColumn('identifier', 'string', ['length' => 200]);
        $issuers->addColumn('document', 'text');
        $issuers->addColumn('revision', 'integer');
        $issuers->addColumn('changed_at', 'datetime_immutable');
        $issuers->addColumn('changed_by', 'string', ['length' => 200]);
        $issuers->setPrimaryKey(['name']);
        $issuers->addUniqueIndex(['identifier'], 'issuers_identifier_idx');

        // Only so that an issuer and its profiles are read with one query. A profile that is not there gives nothing.
        $profiles = $schema->createTable('issuer_profiles');
        $profiles->addColumn('issuer', 'string', ['length' => 24]);
        $profiles->addColumn('profile', 'string', ['length' => 24]);
        $profiles->setPrimaryKey(['issuer', 'profile']);
        $profiles->addForeignKeyConstraint('issuers', ['issuer'], ['name'], ['onDelete' => 'CASCADE'], 'issuer_profiles_issuer_fk');
    }
}
