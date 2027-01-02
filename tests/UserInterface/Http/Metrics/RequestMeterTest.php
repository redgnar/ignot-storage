<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Metrics;

use App\Application\Metrics\MeasuredRequest;
use App\Application\Metrics\MigrationMeasure;
use App\Application\Metrics\Port\Metrics;
use App\Domain\Types\TypeName;
use App\Tests\Application\Metrics\Fake\KeptMetrics;
use App\Tests\UserInterface\Http\ApiTestCase;
use PHPUnit\Framework\Attributes\TestWith;

final class RequestMeterTest extends ApiTestCase
{
    private const string ID = '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11';

    private const string OTHER = '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b12';

    private KeptMetrics $metrics;

    protected function setUp(): void
    {
        parent::setUp();
        $this->metrics = new KeptMetrics();
        self::getContainer()->set(Metrics::class, $this->metrics);
        $this->send('POST', '/types', '{"name": "unit", "description": "A unit.", "fields": [{"name": "number", "kind": "integer", "filterable": true, "classification": "public", "description": "Its number."}]}');
        $this->send('POST', '/types', '{"name": "contract", "description": "A contract.", "fields": [{"name": "unit", "kind": "reference", "to": "unit", "required": true, "on_delete": "cascade", "classification": "public", "description": "Its unit."}]}');
        $this->send('PUT', '/objects/unit/' . self::ID, '{"number": 1}', caller: 'anna');
        $this->send('PUT', '/objects/unit/' . self::OTHER, '{"number": 2}', caller: 'anna');
        $this->send('PUT', '/objects/contract/' . self::ID, \sprintf('{"unit": "%s"}', self::ID), caller: 'anna');
        self::assertSame([201, 201, 201, 201, 201], array_column($this->measured(), 2));
        $this->metrics->requests = [];
    }

    public function testARequestIsMeasuredOnceByItsRouteTypeAndStatus(): void
    {
        // WHEN
        $this->send('GET', '/objects/unit?limit=5');
        $this->send('PUT', '/objects/unit/' . self::ID, '{"number": 3}', caller: 'anna');
        $this->send('PUT', '/objects/unit/' . self::ID, '{"number": 3}', caller: 'anna');
        $this->send('PUT', '/objects/unit/' . self::ID, '{"number": "x"}', caller: 'anna');
        $this->send('DELETE', '/objects/unit/' . self::ID, caller: 'anna');
        $this->send('GET', '/objects/unit/' . self::ID);
        $this->send('GET', '/types/unit');
        $this->send('GET', '/health');

        // THEN
        self::assertSame([
            ['list_objects', 'unit', 200, 2],
            ['write_object', 'unit', 204, 1],
            ['write_object', 'unit', 204, null],
            ['write_object', 'unit', 422, null],
            ['delete_object', 'unit', 204, 2],
            ['get_object', 'unit', 410, null],
            ['get_type', 'unit', 200, null],
            ['health', null, 200, null],
        ], $this->measured());
        self::assertSame([false, true, true, true, true, false, false, false], array_map(static fn(MeasuredRequest $one): bool => $one->write !== null, $this->metrics->requests));
        self::assertGreaterThan(0, $this->metrics->requests[0]->queries);
        self::assertGreaterThan($this->metrics->requests[0]->secondsInDatabase, $this->metrics->requests[0]->seconds);
        self::assertSame(0, $this->metrics->requests[7]->queries);
    }

    /** Otherwise everybody could fill the metrics with names. */
    public function testNoNameIsKeptThatIsNotThereForWhoeverAsks(): void
    {
        // GIVEN
        $token = $this->access()->token('units', ['unit' => ['classifications' => ['public' => 'show']]]);
        $nothing = $this->access()->token('nothing', ['unit' => []]);
        $this->metrics->requests = [];

        // WHEN
        $this->send('GET', '/objects/unheard_of');
        $this->send('GET', '/objects/Not-A-Name');
        $this->send('PUT', '/objects/unheard_of/' . self::ID, '{}', caller: 'anna');
        $this->send('PUT', '/types/unheard_of', '{}');
        $this->send('GET', '/objects/contract', headers: ['Authorization' => 'Bearer ' . $token]);
        $this->send('GET', '/objects/unit', headers: ['Authorization' => 'Bearer ' . $nothing]);
        $this->send('GET', '/objects/unit', headers: ['Authorization' => 'Bearer wrong']);
        $this->send('GET', '/objects/unit', headers: ['Authorization' => null]);
        $this->send('PUT', '/objects/unit/' . self::ID, '{');
        $this->send('PUT', '/profiles/unit', '{}');
        $this->send('GET', '/unheard/of');
        $this->send('PATCH', '/objects/unit');

        // THEN
        self::assertSame(array_fill(0, 12, null), array_column($this->measured(), 1));
        self::assertSame([404, 404, 404, 422, 404, 403, 401, 401, 400, 422, 404, 405], array_column($this->measured(), 2));
        self::assertSame(['', ''], \array_slice(array_column($this->measured(), 0), -2));
    }

    public function testAFailureIsMeasuredToo(): void
    {
        // GIVEN
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(\Doctrine\DBAL\Connection::class, $connection);
        $connection->executeStatement('DROP TABLE data_unit_v1');

        // WHEN
        $this->send('GET', '/objects/unit');
        $this->send('GET', '/health');

        // THEN
        self::assertSame([['list_objects', 'unit', 500, null], ['health', null, 200, null]], $this->measured());
        self::assertSame(0, $this->metrics->requests[1]->queries);
    }

    #[TestWith([\RuntimeException::class])]
    #[TestWith([\Error::class])]
    public function testMeasuringThatFailsChangesNothing(string $failure): void
    {
        // GIVEN
        self::ensureKernelShutdown();
        parent::setUp();
        self::getContainer()->set(Metrics::class, new class ($failure) implements Metrics {
            public function __construct(private string $failure) {}

            public function request(MeasuredRequest $request): void
            {
                throw is_a($this->failure, \Error::class, true) ? new \Error() : new \RuntimeException();
            }

            public function migration(MigrationMeasure $migration): void {}

            public function filesToRemove(TypeName $type, int $files): void {}

            public function upkeepMeasured(\DateTimeImmutable $at): void {}
        });

        // THEN
        self::assertSame(200, $this->send('GET', '/types')->getStatusCode());
        self::assertSame(200, $this->send('GET', '/types')->getStatusCode());
    }

    /** @return list<array{string, string|null, int, int|null}> */
    private function measured(): array
    {
        return array_map(static fn(MeasuredRequest $one): array => [$one->route->value, $one->type?->value, $one->status, $one->objects], $this->metrics->requests);
    }
}
