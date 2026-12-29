<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeDefinitionParser;
use App\Infrastructure\Persistence\DbalTypeCatalogue;
use App\Infrastructure\Persistence\DbalTypeRepository;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use PHPUnit\Framework\Attributes\DataProvider;

final class TypeCatalogueTest extends ConformanceTestCase
{
    private const array TYPES = [
        'orders' => 'What a customer bought.',
        'order_line' => '100% of one ŻÓŁTY product\\!',
        'invoice' => 'What a CUSTOMER pays for an order.',
        'a1' => 'ΟΔΟΣ',
        'a_b' => 'Nothing.',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $repository = new DbalTypeRepository($this->connection, new TypeDefinitionParser());

        foreach (self::TYPES + ['unfinished' => 'An order nobody finished.'] as $name => $description) {
            $type = Type::define($repository->nextId(), self::definition($name, $description), new \DateTimeImmutable());

            if ($name !== 'unfinished') {
                $type->activate();
            }

            $repository->save($type);
        }
    }

    /**
     * @param list<string> $words
     * @param list<string> $expected
     */
    #[DataProvider('searches')]
    public function testItFindsTypesByTheirWords(array $words, array $expected): void
    {
        // WHEN
        $found = new DbalTypeCatalogue($this->connection)->search($words, 100, null);

        // THEN
        self::assertSame($expected, array_column($found, 'name'));
    }

    /** @return iterable<string, array{list<string>, list<string>}> */
    public static function searches(): iterable
    {
        yield 'everything, in the order of bytes' => [[], ['a1', 'a_b', 'invoice', 'order_line', 'orders']];
        yield 'a word in a name or a description' => [['ORDER'], ['invoice', 'order_line', 'orders']];
        yield 'every word' => [['order', 'customer'], ['invoice', 'orders']];
        yield 'letters outside ASCII' => [['żółty'], ['order_line']];
        yield 'a letter with two small forms' => [['οδοσ'], ['a1']];
        yield 'an accent matters' => [['zółty'], []];
        yield 'a percent sign' => [['0%'], ['order_line']];
        yield 'an underscore' => [['r_l'], ['order_line']];
        yield 'a backslash and an exclamation mark' => [['\\!'], ['order_line']];
    }

    public function testAPageStartsAfterItsCursor(): void
    {
        // WHEN
        $found = new DbalTypeCatalogue($this->connection)->search([], 2, 'a_b');

        // THEN
        self::assertSame(['invoice', 'order_line'], array_column($found, 'name'));
        self::assertSame(self::TYPES['invoice'], $found[0]->description);
        self::assertSame('1.0', $found[0]->version->toString());
    }

    /** The locale of the image orders like bytes too, so the order alone would not show a missing collation. */
    public function testPostgreSqlOrdersNamesByBytesInAnyLocale(): void
    {
        // WHEN
        $collation = $this->connection->createSchemaManager()->introspectTable('types')->getColumn('name')->getPlatformOptions()['collation'] ?? null;

        // THEN
        self::assertSame($this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform ? 'C' : $collation, $collation);
    }

    private static function definition(string $name, string $description): TypeDefinition
    {
        return new TypeDefinitionParser()->parse(json_encode(['name' => $name, 'description' => $description, 'fields' => [
            ['name' => 'number', 'kind' => 'integer', 'classification' => 'public', 'description' => 'A number.'],
        ]], \JSON_THROW_ON_ERROR));
    }
}
