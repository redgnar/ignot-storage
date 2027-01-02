<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\PageSize;
use App\Application\Types\DefineType;
use App\Application\Types\Exception\DefinitionLockTaken;
use App\Application\Types\Port\TypeTables;
use App\Application\Types\ReferencedTypes;
use App\Application\Types\SearchWords;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Infrastructure\Persistence\DbalDefinitionLock;
use App\Infrastructure\Persistence\DbalReferrerReader;
use App\Infrastructure\Persistence\DbalTypeCatalogue;
use App\Infrastructure\Persistence\DbalTypeRepository;
use App\Infrastructure\Persistence\DbalTypeTables;
use App\Tests\Application\Types\Fake\RememberedChanges;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Symfony\Component\Clock\MockClock;

final class DefineTypeTest extends ConformanceTestCase
{
    private DbalTypeRepository $types;

    private DbalTypeTables $tables;

    /** @var list<TypeName> */
    private array $defined = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->types = new DbalTypeRepository($this->connection, new TypeDefinitionParser());
        $this->tables = new DbalTypeTables($this->connection);
    }

    protected function tearDown(): void
    {
        foreach ($this->defined as $name) {
            $this->tables->drop($name, new MajorVersion(1));
        }

        parent::tearDown();
    }

    public function testADefinedTypeIsReadBackAndHasATable(): void
    {
        // GIVEN
        $definition = self::definition('order', 'Zamówienie 😀');

        // WHEN
        $this->define($definition);
        $this->define($definition);

        // THEN
        $type = $this->types->find(new TypeName('order'));
        self::assertTrue($type?->isActive());
        self::assertTrue($type->definition->equals($definition));
        self::assertSame('1.0', $type->version->toString());
        self::assertSame('2026-12-29T09:00:00+00:00', $type->createdAt->format(\DATE_ATOM));
        self::assertTrue($this->connection->createSchemaManager()->tablesExist(['data_order_objects', 'data_order_changes', 'data_order_v1']));
    }

    public function testAnotherDefinitionCanFollowAnInterruptedOne(): void
    {
        // GIVEN
        $breaking = new class ($this->tables) implements TypeTables {
            public function __construct(private readonly TypeTables $tables) {}

            public function create(TypeDefinition $definition, MajorVersion $major): void
            {
                $this->tables->create($definition, $major);

                throw new \RuntimeException('Interrupted.');
            }

            public function drop(TypeName $type, MajorVersion $major): void
            {
                $this->tables->drop($type, $major);
            }
        };

        try {
            $this->define(self::definition('order', 'The first one.'), $breaking);
            self::fail('Nothing interrupted it.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Interrupted.', $exception->getMessage());
        }

        $left = $this->types->find(new TypeName('order'));
        self::assertSame($this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, $left !== null);
        self::assertCount(0, new DbalTypeCatalogue($this->connection)->search(SearchWords::in(''), new PageSize(10), null, null));
        $definition = self::definition('order', 'The second one.');

        // WHEN
        $this->define($definition);

        // THEN
        self::assertTrue($this->types->find(new TypeName('order'))?->definition->equals($definition));
        self::assertTrue($this->types->find(new TypeName('order'))?->isActive());
    }

    public function testTwoTypesAreNotDefinedAtOnce(): void
    {
        // GIVEN
        $other = DriverManager::getConnection($this->connection->getParams());
        $refused = false;

        // WHEN
        new DbalDefinitionLock($this->connection)->hold(static function () use ($other, &$refused): void {
            try {
                new DbalDefinitionLock($other, 1)->hold(static fn() => self::fail('Both hold the lock.'));
            } catch (DefinitionLockTaken) {
                $refused = true;
            }
        });

        // THEN
        self::assertTrue($refused);
        $taken = false;
        new DbalDefinitionLock($other, 1)->hold(static function () use (&$taken): void {
            $taken = true;
        });
        self::assertTrue($taken);
        $other->close();
    }

    private function define(TypeDefinition $definition, ?TypeTables $tables = null): void
    {
        $this->defined[] = $definition->name;
        new DefineType(new DbalDefinitionLock($this->connection), $this->types, $tables ?? $this->tables, new ReferencedTypes($this->types, new DbalReferrerReader($this->connection, $this->types)), new MockClock('2026-12-29 10:00:00 +01:00'), new RememberedChanges())($definition);
    }

    private static function definition(string $name, string $description): TypeDefinition
    {
        return new TypeDefinitionParser()->parse(json_encode(['name' => $name, 'description' => $description, 'fields' => [
            ['name' => 'number', 'kind' => 'integer', 'classification' => 'public', 'description' => $description, 'filterable' => true],
        ]], \JSON_THROW_ON_ERROR));
    }
}
