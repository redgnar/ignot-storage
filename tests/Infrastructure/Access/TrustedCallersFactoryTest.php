<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Access;

use App\Application\Access\ApplicationKey;
use App\Infrastructure\Access\TrustedCallersFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TrustedCallersFactoryTest extends TestCase
{
    public function testTheNetworkIsBelieved(): void
    {
        // WHEN
        $callers = TrustedCallersFactory::create('network', '');

        // THEN
        self::assertTrue($callers->trust(null));
        self::assertTrue($callers->trust(new ApplicationKey('anything')));
    }

    public function testEveryApplicationHasAKeyOfItsOwn(): void
    {
        // WHEN
        $callers = TrustedCallersFactory::create('key', self::entry('billing', 'one') . ',' . self::entry('archive', 'two'));

        // THEN
        self::assertTrue($callers->trust(new ApplicationKey('one')));
        self::assertTrue($callers->trust(new ApplicationKey('two')));
        self::assertFalse($callers->trust(new ApplicationKey('three')));
        self::assertFalse($callers->trust(new ApplicationKey(hash('sha256', 'one'))));
        self::assertFalse($callers->trust(new ApplicationKey('')));
        self::assertFalse($callers->trust(null));
    }

    #[DataProvider('unusable')]
    public function testASettingItCannotUseIsRefused(string $callers, string $keys, string $message): void
    {
        // THEN
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        // WHEN
        TrustedCallersFactory::create($callers, $keys);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function unusable(): iterable
    {
        yield 'nothing' => ['', '', 'TRUSTED_CALLERS'];
        yield 'something else' => ['Key', self::entry('billing', 'one'), 'TRUSTED_CALLERS'];
        yield 'keys nobody asks for' => ['network', self::entry('billing', 'one'), 'APPLICATION_KEYS'];
        yield 'no keys' => ['key', '', 'Entry 1 of APPLICATION_KEYS'];
        yield 'a key instead of its hash' => ['key', 'billing:one', 'Entry 1 of APPLICATION_KEYS'];
        yield 'a comma at the end' => ['key', self::entry('billing', 'one') . ',', 'Entry 2 of APPLICATION_KEYS'];
        yield 'a line end' => ['key', self::entry('billing', 'one') . "\n", 'Entry 1 of APPLICATION_KEYS'];
        yield 'a name twice' => ['key', self::entry('billing', 'one') . ',' . self::entry('billing', 'two'), 'Entry 2 of APPLICATION_KEYS'];
        yield 'the hash of nothing' => ['key', self::entry('billing', ''), 'The key of "billing"'];
    }

    private static function entry(string $name, string $key): string
    {
        return $name . ':' . hash('sha256', $key);
    }
}
