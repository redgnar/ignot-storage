<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Tests\StoredAccess;
use App\Tests\TokenSigner;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/** Signed tokens in workers that answer many requests, on every database. */
final class SignedTokensTest extends ObjectsConformanceTestCase
{
    private ?RunningServer $server = null;

    /** @var array<string, TokenSigner> */
    private array $signers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->define('ticket', [['name' => 'owner', 'kind' => 'text', 'max_length' => 50, 'filterable' => true]]);
        StoredAccess::in(self::getContainer())->token('reader', ['ticket' => ['filter' => 'owner == given.owner', 'classifications' => ['public' => 'show']]], ['owner' => 'nobody']);
        $this->signers = ['north' => TokenSigner::es256(), 'south' => TokenSigner::rs256()];

        foreach ([1 => 'secretnorth', 2 => 'secretsouth'] as $number => $owner) {
            $this->write($this->connection, 'ticket', $number, \sprintf('{"owner": "%s"}', $owner));
        }
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        parent::tearDown();
    }

    public function testRequestsAtTheSameTimeAndInOneWorkerShareNothing(): void
    {
        foreach (['http.pool.num_workers=1', 'http.pool.num_workers=4'] as $workers) {
            // GIVEN
            $this->server = new RunningServer($workers);
            $this->register('north');
            $this->register('south');
            $expected = [
                'north' => [200, $this->server->answer('GET', '/objects/ticket', token: $this->token('north'))[1]],
                'south' => [200, $this->server->answer('GET', '/objects/ticket', token: $this->token('south'))[1]],
                'forged' => [401, $this->server->answer('GET', '/objects/ticket')[1]],
            ];
            self::assertStringContainsString('secretnorth', $expected['north'][1]);
            self::assertStringNotContainsString('secretsouth', $expected['north'][1]);
            self::assertStringContainsString('secretsouth', $expected['south'][1]);
            $asked = $wanted = [];

            for ($round = 0; $round < 20; ++$round) {
                foreach (['north' => $this->token('north'), 'forged' => $this->signers['south']->sign($this->claims('north')), 'south' => $this->token('south')] as $who => $token) {
                    $asked[] = ['/objects/ticket', $token];
                    $wanted[] = $expected[$who];
                }
            }

            // WHEN
            $answers = $this->server->readAtOnce($asked);

            // THEN
            self::assertSame($wanted, $answers);
            $this->server->stop();
        }
    }

    public function testAChangeAnywhereCountsWithTheNextRequestOfAWorker(): void
    {
        // GIVEN
        $this->server = new RunningServer('http.pool.num_workers=1');
        $this->register('north');
        $token = $this->token('north');
        $server = $this->server;
        $ask = static fn(): int => $server->answer('GET', '/objects/ticket', token: $token)[0];
        $statuses = [$ask()];

        // WHEN
        foreach ([
            'UPDATE profiles SET document = ? WHERE name = \'reader\'' => '{"description":"A.","parameters":["owner","more"],"types":{"ticket":{"filter":"owner == given.owner and owner != given.more"}}}',
            'DELETE FROM issuer_profiles WHERE profile <> ?' => '',
            'DELETE FROM issuers WHERE name <> ?' => '',
        ] as $change => $value) {
            $this->connection->executeStatement($change, [$value]);
            $statuses[] = $ask();
        }

        // THEN
        self::assertSame([200, 401, 401, 401], $statuses);
    }

    public function testNothingOfATokenOrAKeyIsToldAnywhere(): void
    {
        // GIVEN
        $this->server = new RunningServer('http.pool.num_workers=1');
        $this->register('north');
        $stranger = ['iss' => 'https://secretstranger.example'] + $this->claims('north');
        $tokens = [
            $this->token('north'),
            $this->signers['south']->sign($this->claims('north')),
            $this->signers['south']->sign($stranger, ['kid' => 'secretkey', 'jku' => 'https://secretaddress.example']),
            $this->signers['north']->sign(['aud' => 'secretaudience'] + $this->claims('north')),
            $this->signers['north']->sign(['secret_owner' => ['secretlist']] + $this->claims('north')),
        ];

        // WHEN
        $told = '';

        foreach ($tokens as $token) {
            [$status, $body] = $this->server->answer('GET', '/objects/ticket', token: $token);
            $told .= $status === 200 ? '' : $body;
            $told .= $this->server->answer('DELETE', '/access-tokens', token: $token)[1];
            $told .= $this->server->answer('GET', '/objects/ticket?access_token=' . $token)[1];
        }

        $told .= $this->server->answer('PUT', '/issuers/north', strtr($this->registration('north'), ['PUBLIC KEY' => 'PRIVATE KEY']))[1];
        $told .= $this->server->metrics() . $this->server->log();
        self::assertNotNull(self::$kernel);

        foreach (['text', 'json'] as $format) {
            $command = new CommandTester(new Application(self::$kernel)->find('app:diagnose'));
            $command->execute(['--format' => $format]);
            $told .= $command->getDisplay();
        }

        foreach ($this->connection->createSchemaManager()->introspectTableNames() as $table) {
            $name = $table->getUnqualifiedName()->getValue();
            $told .= str_starts_with($name, 'data_') || $name === 'issuers' ? '' : json_encode($this->connection->fetchAllAssociative('SELECT * FROM ' . $name), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
        }

        // THEN
        self::assertStringContainsString('Reading needs a valid access token.', $told);
        self::assertStringNotContainsString('secret', $told);
        self::assertStringNotContainsString(explode("\n", $this->signers['north']->publicKey())[1], stripslashes($told));

        foreach ($tokens as $token) {
            foreach (explode('.', $token) as $part) {
                self::assertStringNotContainsString($part, $told);
            }
        }
    }

    private function register(string $name): void
    {
        self::assertNotNull($this->server);
        [$status, $body] = $this->server->answer('PUT', '/issuers/' . $name, $this->registration($name));
        self::assertLessThan(300, $status, $body);
    }

    private function registration(string $name): string
    {
        return json_encode([
            'description' => 'Signs its own.',
            'issuer' => 'https://' . $name . '.example',
            'audience' => 'store',
            'keys' => [$this->signers[$name]->registered()],
            'profiles' => ['reader'],
            'values' => ['owner' => ['claim' => 'secret_owner']],
            'actor_claim' => 'sub',
        ], \JSON_THROW_ON_ERROR);
    }

    private function token(string $name): string
    {
        return $this->signers[$name]->sign($this->claims($name));
    }

    /** @return array<string, mixed> */
    private function claims(string $name): array
    {
        return ['iss' => 'https://' . $name . '.example', 'aud' => 'store', 'iat' => time(), 'exp' => time() + 900, 'sub' => 'secretperson', 'secret_owner' => 'secret' . $name];
    }
}
