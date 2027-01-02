<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Access;

use App\Application\Access\ApplicationKey;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Types\Exception\ValueNotValid;
use App\Infrastructure\Access\TrustedCallersFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class TrustedCallersFactoryTest extends TestCase
{
    public function testTheNetworkIsBelieved(): void
    {
        // WHEN
        $callers = TrustedCallersFactory::create('network', '');

        // THEN
        self::assertNotNull($callers->recognize(null));
        self::assertNotNull($callers->recognize(new ApplicationKey('anything')));
    }

    public function testEveryApplicationHasAKeyOfItsOwn(): void
    {
        // WHEN
        $callers = TrustedCallersFactory::create('key', self::entry('billing', 'one') . ',' . self::entry('archive', 'two'));

        // THEN
        self::assertNotNull($callers->recognize(new ApplicationKey('one')));
        self::assertNotNull($callers->recognize(new ApplicationKey('two')));
        self::assertNull($callers->recognize(new ApplicationKey('three')));
        self::assertNull($callers->recognize(new ApplicationKey(hash('sha256', 'one'))));
        self::assertNull($callers->recognize(new ApplicationKey('')));
        self::assertNull($callers->recognize(null));
    }

    #[TestWith(['one', 'billing', true])]
    #[TestWith(['one', 'billing/anna', true])]
    #[TestWith(['one', 'billing/', true])]
    #[TestWith(['one', 'archive', false])]
    #[TestWith(['one', 'archive/anna', false])]
    #[TestWith(['one', 'billing2', false])]
    #[TestWith(['one', 'Billing/anna', false])]
    #[TestWith(['one', 'anna/billing/', false])]
    #[TestWith(['two', '17', true])]
    #[TestWith(['two', 'billing', false])]
    public function testAnApplicationSignsWithItsOwnName(string $key, string $identity, bool $isItsOwn): void
    {
        // GIVEN
        $caller = TrustedCallersFactory::create('key', self::entry('billing', 'one') . ',' . self::entry('17', 'two'))->recognize(new ApplicationKey($key));
        self::assertNotNull($caller);

        // WHEN
        try {
            $caller->check(new CallerIdentity($identity));
            $accepted = true;
        } catch (ValueNotValid) {
            $accepted = false;
        }

        // THEN
        self::assertSame($isItsOwn, $accepted);
    }

    public function testWhereOnlyTheNetworkIsAskedNobodyHasAName(): void
    {
        // THEN
        $this->expectNotToPerformAssertions();

        // WHEN
        TrustedCallersFactory::create('network', '')->recognize(null)?->check(new CallerIdentity('anybody'));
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
