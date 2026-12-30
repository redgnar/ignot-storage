<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\Exception\ReadInterrupted;
use App\Application\Objects\ListObjects;
use App\Application\Objects\ListParameters;
use App\Application\Objects\ObjectPage;
use App\Application\Objects\ObjectQuery;
use App\Application\Objects\ObjectSort;
use App\Application\Objects\ObjectView;
use App\Application\PageSize;
use App\Application\Types\GetType;
use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectContentParser;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Infrastructure\Persistence\DbalTypeRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;

final class ListsTest extends ObjectsConformanceTestCase
{
    public function testAListIsWrittenChangedAndTakenAway(): void
    {
        // GIVEN
        $type = $this->order(versioned: true, audited: true);

        foreach ([
            '{"number": 1, "items": [{"name": "b", "price": 1.5}, {"name": "a"}], "tags": ["x", "x", ""]}' => [2, 3],
            '{"number": 1, "items": [{"name": "a"}, {"name": "b", "price": 1.5}, {"price": 2}], "tags": ["x", "x", ""]}' => [3, 3],
            '{"number": 2}' => [0, 0],
            '{"number": 2, "tags": ["y"]}' => [0, 1],
        ] as $json => $rows) {
            // WHEN
            $this->write($this->connection, 'order', 1, $json);

            // THEN
            self::assertTrue($this->stored($type, 1)->equals(ObjectContentParser::parse($type->definition->fields, $json)), $json);
            self::assertEquals($rows, [$this->connection->fetchOne('SELECT COUNT(*) FROM data_order_v1_items'), $this->connection->fetchOne('SELECT COUNT(*) FROM data_order_v1_tags')]);
        }

        self::assertSame(['["number","items","tags"]', '["items"]', '["number","items","tags"]', '["tags"]'], $this->connection->fetchFirstColumn('SELECT fields FROM data_order_changes ORDER BY seq'));

        // WHEN
        self::assertSame(5, $this->restore('order', 1, 1, 'somebody', '13:00:00'));

        // THEN
        self::assertSame(['b', 'a'], $this->connection->fetchFirstColumn('SELECT name FROM data_order_v1_items ORDER BY _position'));
    }

    public function testOnlyAListThatChangedIsWritten(): void
    {
        // GIVEN
        $this->order();
        $this->write($this->connection, 'order', 1, '{"items": [{"name": "a"}], "tags": ["x"]}');

        // WHEN
        // The object is read for the comparison before this, so the write does not know of it.
        $this->write($this->connection, 'order', 1, '{"items": [{"name": "b"}], "tags": ["x"]}', meanwhile: function (): void {
            $this->connection->executeStatement("UPDATE data_order_v1_tags SET value = 'y'");
        });

        // THEN
        self::assertSame(['b', 'y'], [$this->connection->fetchOne('SELECT name FROM data_order_v1_items'), $this->connection->fetchOne('SELECT value FROM data_order_v1_tags')]);
    }

    public function testEveryKindCanBeInAList(): void
    {
        // GIVEN
        $kinds = [
            'text' => [[], ['', ' ą', '😀']],
            'integer' => [[], [\PHP_INT_MAX, -1, 0]],
            'decimal' => [['precision' => 15, 'scale' => 2], [9999999999999.99, -0.01, 0]],
            'date' => [[], ['9999-12-31', '0001-01-01']],
            'datetime' => [[], ['2026-12-31T23:59:59+01:00', '0001-01-01T00:00:00Z']],
            'boolean' => [[], [true, false, true]],
            'choice' => [['options' => ['b', '10', '1']], ['10', 'b', '1']],
            'external_address' => [[], ['https://example.com/a?b']],
        ];
        $fields = $content = $inner = [];

        foreach ($kinds as $kind => [$options, $values]) {
            $fields[] = ['name' => $kind . '_list', 'kind' => 'list', 'of' => ['kind' => $kind] + $options];
            $inner[] = self::field($kind . '_field', $kind, $options);
            $content[$kind . '_list'] = $values;
            $content['all'][0][$kind . '_field'] = $values[0];
        }

        $type = $this->define('order', [...$fields, ['name' => 'all', 'kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => $inner]]]);
        $json = json_encode($content, \JSON_THROW_ON_ERROR);

        // WHEN
        $this->write($this->connection, 'order', 1, $json);

        // THEN
        self::assertTrue($this->stored($type, 1)->equals(ObjectContentParser::parse($type->definition->fields, $json)));
    }

    public function testTheLongestListIsWrittenAndRead(): void
    {
        // GIVEN
        $names = array_map(static fn(int $number): string => 'f' . $number, range(1, 40));
        $type = $this->define('order', [['name' => 'items', 'kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => array_map(static fn(string $name): array => self::field($name, 'integer'), $names)]]]);
        $json = json_encode(['items' => array_map(static fn(int $number): array => array_fill_keys($names, $number), range(1, 1000))], \JSON_THROW_ON_ERROR);

        // WHEN
        $this->write($this->connection, 'order', 1, $json);

        // THEN
        self::assertSame($json, $this->stored($type, 1)->toJson());
    }

    public function testEveryObjectOfAPageHasItsOwnEntries(): void
    {
        // GIVEN
        $this->order();
        $lists = [1 => ['a', 'b'], 2 => [], 3 => ['b'], 4 => [], 5 => ['c', 'a', 'c']];

        foreach ($lists as $number => $tags) {
            $this->write($this->connection, 'order', $number, json_encode(['number' => 10 - $number, 'tags' => $tags], \JSON_THROW_ON_ERROR));
        }

        // WHEN
        $first = $this->page(new ListParameters('tags', '', 'number', '', new PageSize(3)));
        $second = $this->page(new ListParameters('tags', '', 'number', $first->next ?? '', new PageSize(3)));

        // THEN
        self::assertSame([5 => ['c', 'a', 'c'], 4 => [], 3 => ['b']], self::tags($first));
        self::assertSame([2 => [], 1 => ['a', 'b']], self::tags($second));
        self::assertNull($second->next);
        self::assertSame([], self::tags($this->page(new ListParameters('', 'number == 100', '', '', new PageSize(3)))));
    }

    public function testOnlyListsThatWereAskedForAreRead(): void
    {
        // GIVEN
        $this->order();
        $this->write($this->connection, 'order', 1, '{"number": 1, "items": [{"name": "a"}], "tags": ["x"]}');

        // WHEN
        $content = $this->page(new ListParameters('items', '', '-number', '', new PageSize(1)))->objects->last()?->content;

        // THEN
        self::assertNotNull($content?->valueOf(new FieldName('items')));
        self::assertNull($content->valueOf(new FieldName('tags')));
    }

    public function testAPageWithTooManyEntriesIsRefused(): void
    {
        // GIVEN
        $fields = array_map(static fn(int $number): array => self::field('f' . $number, 'integer'), range(1, 50));
        $this->define('order', [
            ['name' => 'number', 'kind' => 'integer'],
            ['name' => 'items', 'kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => $fields]],
            ['name' => 'tags', 'kind' => 'list', 'of' => ['kind' => 'integer']],
        ]);
        $items = static fn(int $count): array => array_fill(0, $count, ['f1' => 1]);

        // 2000 entries of 50 fields are as many as fit.
        foreach ([1 => ['items' => $items(1000)], 2 => ['items' => $items(1000)], 3 => ['tags' => [1]], 4 => ['items' => $items(1)]] as $number => $content) {
            $this->write($this->connection, 'order', $number, json_encode($content, \JSON_THROW_ON_ERROR));
        }

        // THEN
        self::assertCount(2, $this->page(new ListParameters('', '', '', '', new PageSize(2)))->objects);
        self::assertCount(4, $this->page(new ListParameters('tags', '', '', '', new PageSize(4)))->objects);

        foreach (['another list' => new PageSize(3), 'the same list' => new PageSize(4)] as $size) {
            try {
                // WHEN
                $this->page(new ListParameters('', '', '', '', $size));
                self::fail('The page was read.');
            } catch (QueryNotValid $refusal) {
                // THEN
                self::assertSame(['limit', 'query.too_many_entries'], [$refusal->findings[0]->parameter, $refusal->findings[0]->code]);
            }
        }
    }

    public function testOneObjectIsAlwaysReadWhole(): void
    {
        // GIVEN
        $fields = array_map(static fn(int $number): array => self::field('f' . $number, 'integer'), range(1, 100));
        $lists = array_map(static fn(int $number): array => ['name' => 'l' . $number, 'kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => $fields]], range(1, 2));
        $type = $this->define('order', $lists);
        $json = json_encode(array_fill_keys(['l1', 'l2'], array_fill(0, 1000, ['f1' => 1])), \JSON_THROW_ON_ERROR);

        // WHEN
        $this->write($this->connection, 'order', 1, $json);

        // THEN
        self::assertSame($json, $this->stored($type, 1)->toJson());
        self::assertSame($json, $this->page(new ListParameters('', '', '', '', new PageSize(1)))->objects->last()?->content->toJson());
    }

    public function testAReadIsOfOneStateWhateverIsWrittenMeanwhile(): void
    {
        // GIVEN
        $type = $this->order();
        $write = fn(Connection $connection, string $value): bool => $this->write($connection, 'order', 1, json_encode(['number' => (int) $value, 'items' => [['name' => $value]], 'tags' => [$value, $value]], \JSON_THROW_ON_ERROR));
        $write($this->connection, '1');
        $interrupted = DriverManager::getConnection(['wrapperClass' => InterruptedConnection::class] + $this->connection->getParams());
        $reader = self::reader($interrupted);

        // The default of the server is not to be relied on.
        if ($interrupted->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            $interrupted->executeStatement('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }

        foreach ([
            '2' => static fn(): mixed => $reader->read(ObjectQuery::one($type, new ObjectId(self::id(1))))->last(),
            '3' => static fn(): mixed => new ListObjects(new GetType(new DbalTypeRepository($interrupted, new TypeDefinitionParser())), $reader)(new TypeName('order'), new ListParameters('', '', 'number', '', new PageSize(10)))->objects->last(),
        ] as $next => $read) {
            $before = $this->stored($type, 1);
            $interrupted->afterTheFirst = function () use ($write, $next): void {
                $write($this->otherConnection(), (string) $next);
            };

            // WHEN
            $seen = $read();

            // THEN
            self::assertNull($interrupted->afterTheFirst);
            self::assertInstanceOf(ObjectView::class, $seen);
            self::assertTrue($seen->content->equals($before));
            self::assertFalse($this->stored($type, 1)->equals($before));
        }

        $interrupted->close();
    }

    public function testAPageGivesUpWaitingForItsLists(): void
    {
        // GIVEN
        $type = $this->order();
        $this->write($this->connection, 'order', 1, '{"tags": ["a"]}');
        $page = ObjectQuery::page($type, $type->definition->fields, null, new ObjectSort(), new PageSize(1), null);
        $platform = $this->connection->getDatabasePlatform();

        if ($platform instanceof SQLitePlatform) {
            // Nothing can interrupt it there.
            self::assertCount(1, self::reader($this->connection)->read($page));

            return;
        }

        $other = $this->otherConnection();
        $other->beginTransaction();
        $other->executeStatement($platform instanceof AbstractMySQLPlatform ? 'LOCK TABLES data_order_v1_tags WRITE' : 'LOCK TABLE data_order_v1_tags IN ACCESS EXCLUSIVE MODE');

        try {
            // WHEN
            self::reader($this->connection, 1)->read($page);
            self::fail('The page was read.');
        } catch (ReadInterrupted) {
            // THEN
            self::assertFalse($this->connection->isTransactionActive());
        } finally {
            $other->close();
        }

        self::assertCount(1, self::reader($this->connection, 1)->read($page));
    }

    private function order(bool $versioned = false, bool $audited = false): Type
    {
        return $this->define('order', [
            ['name' => 'number', 'kind' => 'integer', 'filterable' => true],
            ['name' => 'items', 'kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => [self::field('name', 'text', ['max_length' => 20, 'filterable' => true]), self::field('price', 'decimal', ['precision' => 10, 'scale' => 2])]]],
            ['name' => 'tags', 'kind' => 'list', 'of' => ['kind' => 'text']],
        ], $versioned, $audited);
    }

    private function stored(Type $type, int $number): ObjectContent
    {
        return self::reader($this->connection)->read(ObjectQuery::one($type, new ObjectId(self::id($number))))->last()->content ?? self::fail('The object is not there.');
    }

    private function page(ListParameters $parameters): ObjectPage
    {
        return new ListObjects(new GetType(new DbalTypeRepository($this->connection, new TypeDefinitionParser())), self::reader($this->connection))(new TypeName('order'), $parameters);
    }

    /** @return array<int, mixed> the tags of each object, by its number */
    private static function tags(ObjectPage $page): array
    {
        $tags = [];

        foreach ($page->objects as $object) {
            $tags[(int) substr($object->id->value, -12)] = $object->content->valueOf(new FieldName('tags'))?->toJson() ?? [];
        }

        return $tags;
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private static function field(string $name, string $kind, array $options = []): array
    {
        return ['name' => $name, 'kind' => $kind, 'classification' => 'public', 'description' => 'A field.'] + $options;
    }
}
