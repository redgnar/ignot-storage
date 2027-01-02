<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Domain\Types\TypeName;
use App\Tests\EveryRoute;
use App\Tests\StoredAccess;
use App\UserInterface\Http\Door\Door;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouterInterface;

/** Holds EveryRoute to the router and to what is answered. */
final class EveryRouteTest extends ObjectsConformanceTestCase
{
    /** Parts of what only the world with hidden things has. */
    private const array PLANTED = ['Zanzibar', '4711', 'ghost', 'secret', '1971-08-23', '00000000003', '00000000004', EveryRoute::SECRET_FILE, EveryRoute::FILE_OF_HIDDEN];

    /** @var array<mixed> */
    private array $environment;

    protected function setUp(): void
    {
        $this->environment = $_ENV;
        parent::setUp();
    }

    protected function tearDown(): void
    {
        $_ENV = $this->environment;
        parent::tearDown();
    }

    public function testEveryRouteSaysWhatItShows(): void
    {
        // GIVEN
        $said = [...array_keys(EveryRoute::READING), ...array_keys(EveryRoute::WITHOUT_A_TOKEN)];
        $there = array_keys(self::routes());

        // THEN
        sort($said);
        sort($there);
        self::assertSame($there, $said, 'Say in EveryRoute what the new route shows.');

        foreach (EveryRoute::READING as $name => $addresses) {
            foreach ($addresses as $address) {
                self::assertRouteOf($name, $address);
            }
        }

        foreach ([EveryRoute::WRITING_WITH_A_TOKEN, EveryRoute::WITHOUT_A_TOKEN] as $some) {
            foreach ($some as $name => $requests) {
                foreach ($requests as $request) {
                    self::assertRouteOf($name, $request['address']);
                }
            }
        }
    }

    public function testNothingTellsWhetherSomethingIsHidden(): void
    {
        // GIVEN
        $this->plant(true);
        $with = $this->answers();
        $this->forget();
        $this->plant(false);

        // WHEN
        $without = $this->answers();

        // THEN
        self::assertSame(array_keys($without), array_keys($with));

        foreach ($with as $asked => $answer) {
            self::assertSame($without[$asked], $answer, $asked);
            $text = rawurldecode(json_encode($answer, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));

            foreach (self::PLANTED as $planted) {
                // A refusal may repeat what was asked for.
                if (!str_contains($asked, $planted)) {
                    self::assertStringNotContainsString($planted, $text, $asked);
                }
            }
        }

        // Otherwise both worlds could be alike because nothing was found in either.
        foreach (EveryRoute::READING as $name => $addresses) {
            self::assertSame(200, $with['management ' . explode(' ', $name)[0] . ' ' . $addresses[0]]['status'], $name);
        }
    }

    public function testWhatNeedsNoTokenAnswersWithWhatItWasSent(): void
    {
        // GIVEN
        $this->plant(true);
        $this->alsoDefined(new TypeName('fresh'));

        foreach (EveryRoute::WITHOUT_A_TOKEN as $name => $requests) {
            foreach ($requests as $request) {
                // WHEN
                $answer = $this->ask(explode(' ', $name)[0], $request['address'], $request['body'] ?? null, str_contains($name, 'withdraw') ? 'Bearer ' . str_repeat('x', 43) : null);

                // THEN
                self::assertSame($request['status'], $answer['status'], $name . ' ' . $answer['body']);
                self::assertStringMatchesFormat($request['answer'], $answer['body'], $name);
            }
        }
    }

    /** What an application redirects a browser to. */
    public function testOneFileIsOpenedAtThePublicDoorByItsAddressAlone(): void
    {
        // GIVEN
        $this->plant(true);
        $this->token();
        $issued = json_decode($this->ask('POST', '/access-tokens', \sprintf('{"profile": "reader", "actor": "u-17", "only": {"type": "note", "id": "%s", "file": "scan"}}', self::id(1)))['body'], true);
        self::assertIsArray($issued);
        self::assertIsString($issued['token']);
        $answer = fn(string $path): array => $this->ask('GET', $path . '?access_token=' . $issued['token']);

        // WHEN
        self::at(Door::Public);

        // THEN
        self::assertSame([200, 'bytes'], [$answer('/files/note/' . EveryRoute::SCAN)['status'], $answer('/files/note/' . EveryRoute::SCAN)['body']]);
        self::assertSame([404, 404, 403, 404], array_column(array_map($answer, ['/files/note/' . EveryRoute::SECRET_FILE, '/files/note/' . EveryRoute::FILE_OF_HIDDEN, '/objects/note/' . self::id(1), '/profiles']), 'status'));
    }

    /** @param bool $hidden whether there is anything the profile does not show */
    private function plant(bool $hidden): void
    {
        $text = ['kind' => 'text', 'max_length' => 20, 'filterable' => true];
        $toUnit = ['kind' => 'reference', 'to' => 'unit', 'filterable' => true];
        $this->define('unit', [self::field('name', $text, 'public'), ...($hidden ? [self::field('secret_text', $text)] : [])], versioned: true, audited: true);
        $this->define('note', [
            self::field('number', ['kind' => 'integer', 'filterable' => true], 'public'),
            self::field('unit', $toUnit, 'public'),
            self::field('scan', ['kind' => 'file'], 'public'),
            self::field('born_on', ['kind' => 'date', 'filterable' => true], 'pii'),
            ...($hidden ? [
                self::field('secret_text', $text),
                self::field('secret_unit', $toUnit),
                self::field('secret_file', ['kind' => 'file']),
                self::field('secret_list', ['kind' => 'list', 'of' => ['kind' => 'integer', 'filterable' => true]]),
            ] : []),
        ], versioned: true, audited: true, lookups: [['equal' => ['unit'], 'sort' => 'number'], ...($hidden ? [['equal' => ['secret_text'], 'sort' => 'number']] : [])]);
        $this->upload(EveryRoute::SCAN, 'scan');
        $this->plantMigration();
        $secret = $hidden ? ['secret_text' => 'Zanzibar-4711'] : [];
        $this->store('unit', 1, ['name' => 'a'] + $secret);
        $note = ['unit' => self::id(1), 'scan' => EveryRoute::SCAN, 'born_on' => $hidden ? '1971-08-23' : '1971-01-02'] + $secret;

        if ($hidden) {
            $this->upload(EveryRoute::SECRET_FILE, 'secret_file');
            $note += ['secret_file' => EveryRoute::SECRET_FILE, 'secret_unit' => self::id(1), 'secret_list' => [1]];
        }

        $this->store('note', 1, ['number' => 7] + $note);
        $this->store('note', 1, ['number' => 8] + $note);
        $this->store('note', 2, ['number' => 1]);

        if ($hidden) {
            $this->upload(EveryRoute::FILE_OF_HIDDEN, 'scan');
            $this->store('note', 3, ['number' => 0, 'unit' => self::id(1), 'scan' => EveryRoute::FILE_OF_HIDDEN]);
            $this->store('note', 4, ['number' => 5, 'unit' => self::id(1)]);
            $this->delete($this->connection, 'note', 4);
            $this->define('ghost', [self::field('number', ['kind' => 'integer'], 'public'), self::field('unit', $toUnit + ['on_delete' => 'refuse'], 'public'), self::field('note', ['kind' => 'reference', 'to' => 'note'], 'public')], versioned: true, audited: true);
            $this->store('ghost', 1, ['number' => 1, 'unit' => self::id(1), 'note' => self::id(1)]);
        }
    }

    /** One that an object does not pass. */
    private function plantMigration(): void
    {
        $number = self::field('number', ['kind' => 'integer'], 'public');
        $this->define('leaflet', [$number]);
        $this->store('leaflet', 1, ['number' => 5]);
        $migrator = new Migrator($this->connection);
        $id = $migrator->start(['name' => 'leaflet', 'description' => 'A type.', 'fields' => [self::described(['max' => 3] + $number)]], [['cast' => ['field' => 'number', 'on_error' => 'reject']]]);
        $this->connection->update('migration_jobs', ['id' => EveryRoute::JOB_ID], ['id' => $id->value]);
        $this->connection->update('types', ['migration_id' => EveryRoute::JOB_ID], ['migration_id' => $id->value]);
        $migrator->run();
    }

    /**
     * @param array<string, mixed> $about
     *
     * @return array<string, mixed>
     */
    private static function field(string $name, array $about, string $classification = 'secret'): array
    {
        return ['name' => $name, 'classification' => $classification] + $about;
    }

    /** @return array<string, array{status: int, headers: array<mixed>, body: string}> by the door, the method and the address */
    private function answers(): array
    {
        $token = $this->token();
        $answers = [];

        foreach (Door::cases() as $door) {
            self::at($door);

            foreach (EveryRoute::READING as $name => $addresses) {
                $method = explode(' ', $name)[0];

                foreach ($addresses as $address) {
                    foreach ([$method, 'HEAD'] as $one) {
                        $answers[\sprintf('%s %s %s', $door->value, $one, $address)] = $this->ask($one, $address, null, 'Bearer ' . $token);
                    }
                }
            }
        }

        self::at(Door::Management);
        $token = $this->writingToken();

        foreach (EveryRoute::WRITING_WITH_A_TOKEN as $name => $requests) {
            foreach ($requests as $number => $request) {
                $method = explode(' ', $name)[0];
                $answer = $this->ask($method, $request['address'], $request['body'], 'Bearer ' . $token, null);
                self::assertSame($request['status'], $answer['status'], $request['body'] . $answer['body']);
                $answers[\sprintf('%d %s %s %s', $number, $method, $request['address'], $request['body'])] = $answer;
            }
        }

        return $answers;
    }

    private function writingToken(): string
    {
        $rule = ['classifications' => ['public' => 'write', 'pii' => 'mask']];

        return StoredAccess::in(self::getContainer())->token('writer', ['unit' => $rule, 'note' => $rule + ['filter' => 'number > 0', 'may' => ['change' => (object) []]]]);
    }

    /** @return string of a profile for which the planted things are hidden */
    private function token(): string
    {
        $rule = ['classifications' => ['public' => 'show', 'pii' => 'mask']];

        return StoredAccess::in(self::getContainer())->token('reader', ['unit' => $rule, 'note' => $rule + ['filter' => 'number > 0'], 'leaflet' => $rule]);
    }

    private static function at(Door $door): void
    {
        $_ENV['DOOR'] = $door->value;
        self::ensureKernelShutdown();
        self::bootKernel();
    }

    /** @param array<string, mixed> $content */
    private function store(string $type, int $number, array $content): void
    {
        $this->write($this->connection, $type, $number, json_encode($content, \JSON_THROW_ON_ERROR));
    }

    private function upload(string $id, string $field): void
    {
        self::assertSame(201, $this->ask('PUT', \sprintf('/files/note/%s?field=%s', $id, $field), '')['status']);
    }

    /** @return array{status: int, headers: array<mixed>, body: string} with nothing that depends on the time */
    private function ask(string $method, string $address, ?string $body = null, ?string $authorization = null, ?string $caller = 'anna'): array
    {
        $server = ($caller === null ? [] : ['HTTP_CALLER_IDENTITY' => $caller]) + ['CONTENT_TYPE' => 'application/json'];
        $files = [];
        $path = null;

        if ($method === 'PUT' && str_starts_with($address, '/files/')) {
            $path = (string) tempnam(sys_get_temp_dir(), 'file');
            file_put_contents($path, 'bytes');
            $files = ['file' => new UploadedFile($path, 'plan.pdf', 'application/pdf', test: true)];
            $server['CONTENT_TYPE'] = 'multipart/form-data';
        }

        // Encoded only where a browser would do it, so that the addresses can be read in EveryRoute.
        $request = Request::create(strtr($address, ['<' => '%3C', '>' => '%3E', '!=' => '!%3D', '==' => '%3D%3D']), $method, files: $files, server: $server + ($authorization === null ? [] : ['HTTP_AUTHORIZATION' => $authorization]), content: $body);
        self::assertNotNull(self::$kernel);
        $response = self::$kernel->handle($request);
        ob_start();
        $response->sendContent();
        $sent = (string) ob_get_clean();
        $headers = $response->headers->all();
        unset($headers['date']);
        ksort($headers);

        if ($path !== null && is_file($path)) {
            unlink($path);
        }

        return ['status' => $response->getStatusCode(), 'headers' => $headers, 'body' => $sent];
    }

    private static function assertRouteOf(string $name, string $address): void
    {
        [$method, $route] = explode(' ', $name);
        $pattern = self::routes()[$name]->compile()->getRegex();
        self::assertMatchesRegularExpression($pattern, explode('?', $address)[0], \sprintf('%s does not ask %s with %s.', $address, $route, $method));
    }

    /** @return array<string, Route> by the method and the name */
    private static function routes(): array
    {
        $router = self::getContainer()->get('router');
        self::assertInstanceOf(RouterInterface::class, $router);
        $routes = [];

        foreach ($router->getRouteCollection() as $name => $route) {
            foreach ($route->getMethods() as $method) {
                $routes[$method . ' ' . $name] = $route;
            }
        }

        return $routes;
    }
}
