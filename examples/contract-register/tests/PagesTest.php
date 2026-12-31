<?php

declare(strict_types=1);

namespace ContractRegister\Tests;

use ContractRegister\Kernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;

final class PagesTest extends TestCase
{
    private static RunningStore $store;

    public static function setUpBeforeClass(): void
    {
        $_SERVER['STORE_URL'] = RunningStore::URL;
        self::$store = new RunningStore();
        $application = new Application(new Kernel('test', true));
        $application->setAutoExit(false);

        foreach ([['command' => 'register:types'], ['command' => 'register:profile'], ['command' => 'register:generate', '--counterparties' => '120']] as $command) {
            self::assertSame(0, new ApplicationTester($application)->run($command));
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::$store->stop();
        unset($_SERVER['STORE_URL']);
    }

    public function testCounterpartiesAreFoundByTheBeginningOfTheirName(): void
    {
        // WHEN
        $all = self::rows('/');
        $found = self::rows('/?name=Now');

        // THEN
        self::assertCount(50, $all);
        self::assertNotSame([], $found);
        self::assertSame([], array_filter($found, static fn(string $row): bool => preg_match('/^\S+ Now/', $row) !== 1));
    }

    public function testAListGoesOnWithItsFilterAndItsOrder(): void
    {
        // GIVEN
        $seen = [];
        $path = '/contracts?status=active&sort=-ends_on';

        // WHEN
        while ($path !== null) {
            $page = self::page($path);
            $seen = [...$seen, ...$page->filter('tbody tr')->each(static fn(Crawler $row): string => $row->filter('td')->eq(4)->text() . ' ' . $row->filter('td')->eq(6)->text())];
            $next = $page->filter('a[rel=next]');
            $path = $next->count() === 0 ? null : (string) $next->attr('href');
        }

        // THEN
        $sorted = $seen;
        rsort($sorted);
        self::assertGreaterThan(100, \count($seen));
        self::assertSame($sorted, $seen);
        self::assertStringStartsWith('active ', $seen[0]);
        self::assertStringStartsWith('active ', array_last($seen));
    }

    public function testUnitsAreOfferedBelowThoseTheyBelongTo(): void
    {
        // WHEN
        $units = self::page('/contracts')->filter('select[name=unit] option')->each(static fn(Crawler $option): string => $option->text());

        // THEN
        self::assertCount(27, $units);
        self::assertSame(['all', 'The organisation'], \array_slice($units, 0, 2));
        self::assertStringStartsWith('– Department', $units[2]);
        self::assertStringStartsWith('– – ', $units[3]);
    }

    public function testTheCardOfACounterpartyShowsWhatBelongsToThem(): void
    {
        // GIVEN
        $link = self::page('/contracts?status=terminated')->filter('tbody a')->first();

        // WHEN
        $card = self::page((string) $link->attr('href'));

        // THEN
        self::assertSame($link->text(), $card->filter('h1')->text());
        self::assertGreaterThan(0, $card->filter('h2:contains("Addresses") + dl dt')->count());
        self::assertStringContainsString('terminated', $card->filter('h2:contains("Contracts") + div')->text());
    }

    public function testAnAddressLeadsToItsCounterparty(): void
    {
        // WHEN
        $rows = self::page('/addresses?city=Lub')->filter('tbody tr');

        // THEN
        self::assertGreaterThan(0, $rows->count());
        self::assertSame(['Lublin'], array_values(array_unique($rows->each(static fn(Crawler $row): string => $row->filter('td')->first()->text()))));
        self::assertSame($rows->first()->filter('a')->text(), self::page((string) $rows->first()->filter('a')->attr('href'))->filter('h1')->text());
    }

    #[DataProvider('refused')]
    public function testARefusalOfTheStoreIsShown(string $path, int $status, string $reason): void
    {
        // WHEN
        $page = self::page($path, $status);

        // THEN
        self::assertStringContainsString($reason, $page->filter('main')->text());
    }

    /** @return iterable<string, array{string, int, string}> */
    public static function refused(): iterable
    {
        yield 'a value the field cannot have' => ['/contracts?status=lost', 400, 'not one of the options'];
        yield 'a field that is none' => ['/contracts?sort=price', 400, 'price'];
        yield 'nobody' => ['/counterparties/0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11', 404, '0195c1a2'];
    }

    public function testAStoreThatIsNotThereIsSaidAtOnce(): void
    {
        // GIVEN
        $_SERVER['STORE_URL'] = 'http://nowhere.invalid';
        $start = microtime(true);

        try {
            // WHEN
            $page = self::page('/contracts', 503);
        } finally {
            $_SERVER['STORE_URL'] = RunningStore::URL;
        }

        // THEN
        self::assertStringContainsString('does not answer', $page->filter('main')->text());
        self::assertLessThan(5.0, microtime(true) - $start);
    }

    public function testTheChosenOrderStaysWhenTheFilterChanges(): void
    {
        // WHEN
        $form = self::page('/contracts?sort=-starts_on')->filter('form')->form();

        // THEN
        self::assertSame('-starts_on', $form->getValues()['sort']);
    }

    /** @return list<string> */
    private static function rows(string $path): array
    {
        return self::page($path)->filter('tbody tr')->each(static fn(Crawler $row): string => $row->text());
    }

    private static function page(string $path, int $status = 200): Crawler
    {
        $kernel = new Kernel('test', true);
        $response = $kernel->handle(Request::create($path));
        self::assertSame($status, $response->getStatusCode(), (string) $response->getContent());

        return new Crawler((string) $response->getContent(), 'http://localhost' . $path);
    }
}
