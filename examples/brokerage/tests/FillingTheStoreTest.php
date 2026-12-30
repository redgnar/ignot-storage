<?php

declare(strict_types=1);

namespace Brokerage\Tests;

use Brokerage\Kernel;
use Brokerage\Office\GeneratedOffice;
use Brokerage\Store\ObjectType;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class FillingTheStoreTest extends TestCase
{
    private const int CUSTOMERS = 120;

    private RunningStore $store;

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

    public function testAnOfficeIsWrittenAndIsLeftAloneTheSecondTime(): void
    {
        // GIVEN
        $all = 0;

        foreach (new GeneratedOffice(self::CUSTOMERS, 1)->batches() as $batch) {
            $all += \count($batch);
        }

        // WHEN
        self::command('office:types');
        $first = self::command('office:generate');

        // THEN
        self::assertStringContainsString(\sprintf('%d objects are new, 0 were left', $all), $first);

        // GIVEN somebody changes one customer and deletes another with their addresses
        $changed = $this->customer(true);
        $this->request('PUT', $changed, ['tags' => ['changed here']] + $this->content($changed));
        $deleted = $this->customer(false);
        self::assertSame(204, $this->request('DELETE', $deleted)->getStatusCode());

        // WHEN
        self::command('office:types');
        $second = self::command('office:generate');

        // THEN
        self::assertStringContainsString(\sprintf('0 objects are new, %d were left', $all), $second);
        self::assertSame(['changed here'], $this->content($changed)['tags']);
        self::assertSame(410, $this->request('GET', $deleted)->getStatusCode());
    }

    /** The address of a customer with a contract, or of one without any. */
    private function customer(bool $withContracts): string
    {
        foreach (new GeneratedOffice(self::CUSTOMERS, 1)->batches() as $batch) {
            foreach ($batch as $object) {
                if ($object->type !== ObjectType::Customer) {
                    continue;
                }

                $answer = $this->request('GET', '/objects/contract?limit=1&filter=' . rawurlencode(\sprintf("customer == '%s'", $object->id->value)));

                if (($answer->toArray()['objects'] === []) === !$withContracts) {
                    return '/objects/customer/' . $object->id->value;
                }
            }
        }

        self::fail('No such customer.');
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
        $response = HttpClient::create()->request($method, RunningStore::URL . $path, [
            'headers' => ['Content-Type' => 'application/json', 'Caller-Identity' => 'test'],
            'body' => $content === null ? '' : json_encode($content, \JSON_THROW_ON_ERROR),
        ]);
        self::assertLessThan(500, $response->getStatusCode());

        return $response;
    }

    private static function command(string $command): string
    {
        $application = new Application(new Kernel('test', true));
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        $status = $tester->run(['command' => $command] + ($command === 'office:generate' ? ['--customers' => (string) self::CUSTOMERS] : []));
        self::assertSame(0, $status, $tester->getDisplay());

        return $tester->getDisplay();
    }
}
