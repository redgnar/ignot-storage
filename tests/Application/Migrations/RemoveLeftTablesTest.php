<?php

declare(strict_types=1);

namespace App\Tests\Application\Migrations;

use App\Application\Migrations\Port\MigrationTables;
use App\Application\Migrations\RemoveLeftTables;
use App\Application\Types\GetType;
use App\Domain\Migrations\Migration;
use App\Domain\Migrations\MigrationId;
use App\Domain\Migrations\MigrationRepository;
use App\Domain\Migrations\WatchedChanges;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\Type;
use App\Tests\Application\Files\Fake\InMemoryFiles;
use App\Tests\Application\Objects\Fake\ImmediateTransaction;
use App\Tests\Application\Types\Fake\FreeLock;
use App\Tests\Application\Types\Fake\InMemoryTypes;
use App\Tests\Domain\Types\DefinitionTestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Clock\MockClock;

final class RemoveLeftTablesTest extends DefinitionTestCase
{
    /** The next one fills tables of the same version. */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testTheTablesOfAnAbandonedMigrationStayWhenTheNextOneFillsThem(bool $isNextOne): void
    {
        // GIVEN
        $types = new InMemoryTypes();
        $type = Type::define($types->nextId(), self::parse([self::field(['name' => 'title'])]), new \DateTimeImmutable('2026-12-30'));
        $type->activate();
        $migration = Migration::of(new MigrationId('0195c1a2-7b3e-7f10-9c44-000000000001'), $type->definition->name, $type->version, new \DateTimeImmutable('2026-12-30'));
        $migration->begin(2, WatchedChanges::none());
        $migration->abandon(new \DateTimeImmutable('2026-12-31'));
        self::assertTrue($migration->hasTables);

        if ($isNextOne) {
            $type->beginMigration(new MigrationId('0195c1a2-7b3e-7f10-9c44-000000000002'));
        }

        $types->save($type);
        $migrations = self::createStub(MigrationRepository::class);
        $migrations->method('find')->willReturn($migration);
        $dropped = [];
        $tables = self::createStub(MigrationTables::class);
        $tables->method('drop')->willReturnCallback(static function (Type $type, MajorVersion $major) use (&$dropped): void {
            $dropped[] = $major->value;
        });

        // WHEN
        new RemoveLeftTables(new GetType($types), new FreeLock(), $migrations, $tables, new InMemoryFiles(), new ImmediateTransaction(), new MockClock('2027-01-01'))($migration->type, $migration->id);

        // THEN
        self::assertSame($isNextOne ? [] : [2], $dropped);
        self::assertFalse($migration->hasTables);
    }
}
