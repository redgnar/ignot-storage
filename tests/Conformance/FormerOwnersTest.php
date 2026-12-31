<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;

/** The column of the owner in a store from before its types could be migrated. */
final class FormerOwnersTest extends ObjectsConformanceTestCase
{
    public function testAnOwnerDoesNotHaveToBeThereAnyMore(): void
    {
        // GIVEN
        $this->define('contract', [['name' => 'title', 'kind' => 'text']]);
        $this->define('contract_term', [['name' => 'title', 'kind' => 'text'], ['name' => 'contract', 'kind' => 'reference', 'to' => 'contract', 'required' => true, 'on_delete' => 'cascade']]);
        $this->write($this->connection, 'contract', 1, '{"title":"a"}');
        $this->write($this->connection, 'contract_term', 2, \sprintf('{"title":"a","contract":"%s"}', self::id(1)));

        foreach (match (true) {
            $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform => ['ALTER TABLE data_contract_term_objects MODIFY owner_id CHAR(36) NOT NULL'],
            $this->connection->getDatabasePlatform() instanceof SQLitePlatform => [
                'DROP INDEX ix1_data_contract_term_objects',
                "ALTER TABLE data_contract_term_objects ADD COLUMN former CHAR(36) NOT NULL DEFAULT ''",
                'UPDATE data_contract_term_objects SET former = owner_id',
                'ALTER TABLE data_contract_term_objects DROP COLUMN owner_id',
                'ALTER TABLE data_contract_term_objects RENAME COLUMN former TO owner_id',
                'CREATE INDEX ix1_data_contract_term_objects ON data_contract_term_objects (owner_id, id)',
            ],
            default => ['ALTER TABLE data_contract_term_objects ALTER owner_id SET NOT NULL'],
        } as $sql) {
            $this->connection->executeStatement($sql);
        }

        self::assertSame(['Different column data_contract_term_objects.owner_id'], $this->differences());
        $this->connection->executeStatement("DELETE FROM migration_versions WHERE version LIKE '%20261231230000'");

        // WHEN
        self::ensureKernelShutdown();
        self::bootKernel();
        self::migrate();

        // THEN
        self::assertSame([], $this->differences());
        self::assertSame(self::id(1), $this->connection->fetchOne('SELECT owner_id FROM data_contract_term_objects'));
        $this->delete($this->connection, 'contract', 1);
        self::assertSame([], $this->connection->fetchFirstColumn('SELECT id FROM data_contract_term_v1'));
    }
}
