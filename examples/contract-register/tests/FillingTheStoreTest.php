<?php

declare(strict_types=1);

namespace ContractRegister\Tests;

use ContractRegister\Register\GeneratedRegister;
use ContractRegister\Store\ObjectType;
use ContractRegister\Store\ReadingProfile;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class FillingTheStoreTest extends TestCase
{
    private const int COUNTERPARTIES = 120;

    private RunningStore $store;

    private mixed $token = null;

    protected function setUp(): void
    {
        $_SERVER['STORE_URL'] = RunningStore::URL;
        $this->store = new RunningStore();
    }

    protected function tearDown(): void
    {
        $this->store->stop();
        unset($_SERVER['STORE_URL']);
    }

    public function testARegisterIsWrittenAndIsLeftAloneTheSecondTime(): void
    {
        // GIVEN
        $all = 0;

        foreach (new GeneratedRegister(self::COUNTERPARTIES, 1)->batches() as $batch) {
            $all += \count($batch);
        }

        // WHEN
        $this->store->apply('definitions', '--yes');
        $first = self::generate();

        // THEN
        self::assertStringContainsString(\sprintf('%d objects are there as they were made up, 0 were left', $all), $first);

        // GIVEN somebody changes one counterparty and deletes another with their addresses
        $changed = $this->counterparty(true);
        $this->request('PUT', $changed, ['tags' => ['changed here']] + $this->content($changed));
        $deleted = $this->counterparty(false);
        self::assertSame(204, $this->request('DELETE', $deleted)->getStatusCode());

        // WHEN
        $this->store->apply('definitions', '--check');
        $second = self::generate();

        // THEN
        self::assertMatchesRegularExpression('/, [2-5] were left/', $second);
        self::assertSame(['changed here'], $this->content($changed)['tags']);
        self::assertSame(410, $this->request('GET', $deleted)->getStatusCode());

        // GIVEN somebody who may not see personal data
        $whole = $this->content($changed);
        $this->token = $this->request('POST', '/access-tokens', ['profile' => 'unit_staff', 'actor' => 'test', 'values' => ['unit' => $whole['unit']]])->toArray()['token'] ?? null;

        // WHEN
        $seen = $this->content($changed);

        // THEN
        self::assertIsString($whole['email']);
        self::assertSame([$whole['name'], '…' . mb_substr($whole['email'], -4), $whole['tags']], [$seen['name'], $seen['email'], $seen['tags']]);
        self::assertSame(['relations'], array_keys(array_diff_key($whole, $seen)));
    }

    /** The address of a counterparty with a contract, or of one without any. */
    private function counterparty(bool $withContracts): string
    {
        foreach (new GeneratedRegister(self::COUNTERPARTIES, 1)->batches() as $batch) {
            foreach ($batch as $object) {
                if ($object->type !== ObjectType::Counterparty) {
                    continue;
                }

                $answer = $this->request('GET', '/objects/contract?limit=1&filter=' . rawurlencode(\sprintf("counterparty == '%s'", $object->id->value)));

                if (($answer->toArray()['objects'] === []) === !$withContracts) {
                    return '/objects/counterparty/' . $object->id->value;
                }
            }
        }

        self::fail('No such counterparty.');
    }

    /** @return array<mixed> */
    private function content(string $path): array
    {
        $content = $this->request('GET', $path)->toArray()['content'] ?? null;
        self::assertIsArray($content);

        return $content;
    }

    /** @param array<mixed>|null $content */
    private function request(string $method, string $path, ?array $content = null): ResponseInterface
    {
        if ($method === 'GET') {
            $this->token ??= $this->request('POST', '/access-tokens', ['profile' => ReadingProfile::Everything->value, 'actor' => 'test'])->toArray()['token'] ?? null;
            self::assertIsString($this->token);
        }

        $response = HttpClient::create()->request($method, RunningStore::URL . $path, [
            'auth_bearer' => $method === 'GET' ? $this->token : null,
            'headers' => ['Content-Type' => 'application/json', 'Caller-Identity' => 'test'],
            'body' => $content === null ? '' : json_encode($content, \JSON_THROW_ON_ERROR),
        ]);
        self::assertLessThan(500, $response->getStatusCode());

        return $response;
    }

    private static function generate(): string
    {
        return RunningStore::command(['command' => 'register:generate', '--counterparties' => (string) self::COUNTERPARTIES]);
    }
}
