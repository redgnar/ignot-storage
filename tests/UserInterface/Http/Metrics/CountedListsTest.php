<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Metrics;

use App\Application\Diagnostics\CountLists;
use App\Application\Diagnostics\Port\ListStatistics;
use App\Application\Metrics\MeasuredRequest;
use App\Application\Metrics\RouteName;
use App\Infrastructure\Diagnostics\ShapeDocument;
use App\Tests\Application\Diagnostics\Fake\KeptListStatistics;
use App\Tests\UserInterface\Http\ApiTestCase;
use App\UserInterface\Http\Metrics\SlowRequestLog;
use Doctrine\DBAL\Connection;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\MockClock;

final class CountedListsTest extends ApiTestCase
{
    private const string ID = '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11';

    public function testOnlyTheShapeOfAListIsKept(): void
    {
        // GIVEN
        $this->defineUnit();
        $token = $this->access()->token('reader', ['unit' => ['filter' => 'region == given.region', 'classifications' => ['public' => 'show']]], ['region' => 'secretregion']);
        $headers = ['Authorization' => 'Bearer ' . $token];

        // WHEN
        $status = $this->send('GET', '/objects/unit?limit=1&sort=-name&filter=' . rawurlencode("name in ['secretname', 'b'] and size > 77123"), headers: $headers)->getStatusCode();

        // THEN
        self::assertSame(200, $status);
        /** @var list<array{calls: int, major: int, total: int, shape: string}> $rows */
        $rows = $this->connection()->fetchAllAssociative('SELECT * FROM list_shapes');
        self::assertCount(1, $rows);
        self::assertSame([1, 1], [$rows[0]['calls'], $rows[0]['major']]);
        self::assertGreaterThan(0, $rows[0]['total']);
        $shape = ShapeDocument::read($rows[0]['shape']);
        self::assertSame(['name in ? and size > ?', 'region == ?', 'name', true], [$shape->filter?->toString(), $shape->profile?->toString(), $shape->sort?->value, $shape->descending]);

        foreach (['secret', '77123', self::ID, $token, 'reader'] as $secret) {
            self::assertStringNotContainsString($secret, json_encode($rows, \JSON_THROW_ON_ERROR));
        }
    }

    public function testWhatWasRefusedOrIsNoListIsNotCounted(): void
    {
        // GIVEN
        $statistics = new KeptListStatistics();
        self::getContainer()->set(ListStatistics::class, $statistics);
        $this->defineUnit();

        // WHEN
        foreach (['?filter=nonsense', '?filter=' . rawurlencode('other == 1'), '?sort=other', '?select=other', '?filter=' . rawurlencode('name == 7'), '?limit=0', '/' . self::ID, '/' . self::ID . '/referrers'] as $address) {
            $this->send('GET', '/objects/unit' . $address);
        }

        $this->send('GET', '/objects/unheard_of?filter=' . rawurlencode('name == "a"'));
        $this->send('GET', '/objects/unit', headers: ['Authorization' => null]);

        // THEN
        self::assertSame([], $statistics->written);

        // WHEN
        $this->send('GET', '/objects/unit');

        // THEN
        self::assertSame([['no filter, sort id' => 1]], $statistics->written);
    }

    public function testCountsThatCannotBeWrittenBreakNothing(): void
    {
        // GIVEN
        $statistics = new KeptListStatistics();
        $lines = $this->log();
        $statistics->answer = new \RuntimeException('The database is away.');
        self::getContainer()->set(ListStatistics::class, $statistics);
        $this->defineUnit();

        // THEN
        self::assertSame([200, 200], [$this->send('GET', '/objects/unit')->getStatusCode(), $this->send('GET', '/objects/unit')->getStatusCode()]);
        self::assertCount(1, $lines);
        self::assertStringStartsWith('A request was not measured: ', $lines[0] ?? '');
    }

    public function testARequestThatAsksNoDatabaseWritesNoCounts(): void
    {
        // GIVEN
        $statistics = new KeptListStatistics();
        $clock = new MockClock('2027-01-01 10:00:00');
        self::getContainer()->set(CountLists::class, new CountLists($statistics, $clock));
        $this->defineUnit();
        $this->send('GET', '/objects/unit');
        $this->send('GET', '/objects/unit');
        $clock->sleep(CountLists::PAUSE);

        // WHEN
        $this->send('GET', '/health');
        $afterHealth = $statistics->times();
        $this->send('GET', '/types/unit');

        // THEN
        self::assertSame([1, 2], [$afterHealth, $statistics->times()]);
    }

    public function testASlowRequestIsSaidInOneLineWithoutValues(): void
    {
        // GIVEN
        $lines = $this->log();
        $_ENV['SLOW_REQUEST_SECONDS'] = '0';
        $this->defineUnit();
        unset($_ENV['SLOW_REQUEST_SECONDS']);
        $token = $this->access()->token('reader', ['unit' => ['filter' => 'region == given.region', 'classifications' => ['public' => 'show']]], ['region' => 'secretregion']);
        $lines->exchangeArray([]);

        // WHEN
        $this->send('GET', '/objects/unit?sort=name&filter=' . rawurlencode("name == 'secretname'"), headers: ['Authorization' => 'Bearer ' . $token]);
        $this->send('GET', '/objects/secrettype/' . self::ID . '?select=secretfield');
        $this->send('GET', '/secretaddress');

        // THEN
        self::assertCount(3, $lines);
        [$list, $object, $nothing] = $lines->getArrayCopy();
        self::assertMatchesRegularExpression('/^Slow: list_objects unit 200 took \d\.\d\d s, \d\.\d\d s of it in \d+ queries\. The list: name == \?, sort name, with the condition of a profile, \d\.\d\d s\.\[\]$/', $list);
        self::assertMatchesRegularExpression('/^Slow: get_object 404 took \d\.\d\d s, \d\.\d\d s of it in \d+ queries\.\[\]$/', $object);
        self::assertStringStartsWith('Slow: no route 404 took ', $nothing);
        self::assertStringNotContainsString('region', $list . $object . $nothing);
        self::assertStringNotContainsString('secret', $list . $object . $nothing);
    }

    public function testASearchIsCountedAndSaidLikeAnyOtherList(): void
    {
        // GIVEN
        $lines = $this->log();
        $_ENV['SLOW_REQUEST_SECONDS'] = '0';
        $this->defineUnit();
        unset($_ENV['SLOW_REQUEST_SECONDS']);
        $lines->exchangeArray([]);

        // WHEN
        $this->send('GET', '/objects/unit?filter=' . rawurlencode("name contains 'secretname' and size == 3"));

        // THEN
        self::assertCount(1, $lines);
        self::assertStringContainsString('The list: name contains ? and size == ?, sort id, ', $lines[0] ?? '');
        $json = $this->connection()->fetchOne('SELECT shape FROM list_shapes');
        self::assertIsString($json);
        $shape = ShapeDocument::read($json);
        self::assertSame('name contains ? and size == ?', $shape->filter?->toString());
    }

    public function testAnEmptyLimitIsNoneSet(): void
    {
        // GIVEN
        $lines = $this->log();
        $_ENV['SLOW_REQUEST_SECONDS'] = '';

        // WHEN
        $status = $this->send('GET', '/health')->getStatusCode();
        unset($_ENV['SLOW_REQUEST_SECONDS']);

        // THEN
        self::assertSame([200, []], [$status, $lines->getArrayCopy()]);
    }

    public function testARequestWithinTheLimitIsNotSaid(): void
    {
        // GIVEN
        $log = self::createMock(LoggerInterface::class);
        $log->expects(self::once())->method('warning');
        $slow = new SlowRequestLog($log, 1);

        // WHEN
        foreach ([0.2, 1.0, 1.01] as $seconds) {
            $slow->tell(new MeasuredRequest(RouteName::none(), null, 200, $seconds, 0, 0, null, null));
        }
    }

    /** @return \ArrayObject<int, string> what the store writes from now on */
    private function log(): \ArrayObject
    {
        /** @var \ArrayObject<int, string> $lines */
        $lines = new \ArrayObject();
        self::getContainer()->set('access_log', new class ($lines) extends AbstractLogger {
            /** @param \ArrayObject<int, string> $lines */
            public function __construct(private readonly \ArrayObject $lines) {}

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if (!str_starts_with((string) $message, 'Definitions: ')) {
                    $this->lines->append($message . json_encode(array_keys($context)));
                }
            }
        });

        return $lines;
    }

    private function defineUnit(): void
    {
        $field = ['classification' => 'public', 'description' => 'A field.', 'filterable' => true];
        $status = $this->send('POST', '/types', json_encode(['name' => 'unit', 'description' => 'A unit.', 'fields' => [
            ['name' => 'name', 'kind' => 'text', 'max_length' => 50, 'searchable' => true, 'required' => true] + $field,
            ['name' => 'size', 'kind' => 'integer', 'required' => true] + $field,
            ['name' => 'region', 'kind' => 'text', 'max_length' => 50, 'classification' => 'pii', 'required' => true] + $field,
        ]], \JSON_THROW_ON_ERROR))->getStatusCode();
        self::assertSame(201, $status);
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
