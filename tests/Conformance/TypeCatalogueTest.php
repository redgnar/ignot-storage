<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\PageSize;
use App\Application\Types\SearchWords;
use App\Application\Types\TypeSummaries;
use App\Application\Types\TypeSummary;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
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

    /** @param list<string> $expected */
    #[DataProvider('searches')]
    public function testItFindsTypesByTheirWords(string $words, array $expected): void
    {
        // WHEN
        $found = new DbalTypeCatalogue($this->connection)->search(SearchWords::in($words), new PageSize(100), null, null);

        // THEN
        self::assertSame($expected, self::names($found));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function searches(): iterable
    {
        yield 'everything, in the order of bytes' => ['', ['a1', 'a_b', 'invoice', 'order_line', 'orders']];
        yield 'a word in a name or a description' => ['ORDER', ['invoice', 'order_line', 'orders']];
        yield 'every word' => ['order customer', ['invoice', 'orders']];
        yield 'letters outside ASCII' => ['żółty', ['order_line']];
        yield 'a letter with two small forms' => ['οδοσ', ['a1']];
        yield 'an accent matters' => ['zółty', []];
        yield 'a percent sign' => ['0%', ['order_line']];
        yield 'an underscore' => ['r_l', ['order_line']];
        yield 'a backslash and an exclamation mark' => ['\\!', ['order_line']];
    }

    public function testAPageStartsAfterItsCursor(): void
    {
        // WHEN
        $found = new DbalTypeCatalogue($this->connection)->search(SearchWords::in(''), new PageSize(1), new TypeName('a_b'), null);

        // THEN
        $first = $found->first(new PageSize(1))->last();
        self::assertSame(['invoice', 'order_line'], self::names($found));
        self::assertSame(self::TYPES['invoice'], $first?->description->value);
        self::assertSame('1.0', $first->version->toString());
    }

    /** The locale of the image orders like bytes too, so the order alone would not show a missing collation. */
    public function testPostgreSqlOrdersNamesByBytesInAnyLocale(): void
    {
        // WHEN
        $collation = $this->connection->createSchemaManager()->introspectTable('types')->getColumn('name')->getPlatformOptions()['collation'] ?? null;

        // THEN
        self::assertSame($this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform ? 'C' : $collation, $collation);
    }

    /** @return list<string> */
    private static function names(TypeSummaries $types): array
    {
        return array_values(array_map(static fn(TypeSummary $type): string => $type->name->value, iterator_to_array($types)));
    }

    private static function definition(string $name, string $description): TypeDefinition
    {
        return new TypeDefinitionParser()->parse(json_encode(['name' => $name, 'description' => $description, 'fields' => [
            ['name' => 'number', 'kind' => 'integer', 'classification' => 'public', 'description' => 'A number.'],
        ]], \JSON_THROW_ON_ERROR));
    }
}
