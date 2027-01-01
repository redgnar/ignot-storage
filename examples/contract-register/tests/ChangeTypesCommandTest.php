<?php

declare(strict_types=1);

namespace ContractRegister\Tests;

use ContractRegister\Command\ChangeTypesCommand;
use ContractRegister\Store\Migrations;
use ContractRegister\Store\StoreClient;
use ContractRegister\Store\StoreRefused;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ChangeTypesCommandTest extends TestCase
{
    public function testATypeThatIsNotThereIsNotDefined(): void
    {
        // GIVEN
        $sent = [];
        $http = new MockHttpClient(static function (string $method, string $url) use (&$sent): MockResponse {
            $sent[] = $method . ' ' . parse_url($url, \PHP_URL_PATH);

            return $method === 'GET' ? new MockResponse('{"title":"Not Found"}', ['http_code' => 404]) : new MockResponse('', ['http_code' => 201]);
        }, 'http://store');
        $command = new ChangeTypesCommand(new StoreClient($http), new Migrations($http), \dirname(__DIR__) . '/changes');

        try {
            // WHEN
            $command(new SymfonyStyle(new ArrayInput([]), new NullOutput()), true);
            self::fail('There is nothing to change.');
        } catch (StoreRefused) {
            // THEN
            self::assertSame(['GET /types/contract/migrations'], $sent);
        }
    }
}
