<?php

declare(strict_types=1);

namespace ContractRegister\Tests;

use ContractRegister\Kernel;
use ContractRegister\Register\GeneratedRegister;
use ContractRegister\Store\Filter;
use ContractRegister\Store\ObjectType;
use ContractRegister\Store\ReadingProfile;
use ContractRegister\Store\StoreAccess;
use ContractRegister\Store\StoredObject;
use ContractRegister\Store\StoreReader;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\TestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Component\HttpKernel\HttpKernelBrowser;

/** One register, whose contracts change while people work with it. */
final class ChangedTypeTest extends TestCase
{
    private static RunningStore $store;
    private static StoreReader $reader;

    /** @var list<StoredObject> of the unit of whoever works, paid and with an end */
    private static array $contracts;

    private static HttpKernelBrowser $formOfThen;
    private static string $secondPageOfThen;

    public static function setUpBeforeClass(): void
    {
        self::$store = RunningStore::filled();
        $http = new RetryableHttpClient(HttpClient::createForBaseUri(RunningStore::URL, ['headers' => ['Content-Type' => 'application/json']]));
        self::$reader = new StoreReader($http, new StoreAccess($http, new ArrayAdapter(), new ReadsAs()));
        $employee = self::$reader->one(ObjectType::Employee, RunningStore::chosen(ReadingProfile::Everything)['employee'], 'unit');
        self::$contracts = self::$reader->page(ObjectType::Contract, '*', new Filter()->equal('unit', $employee->text('unit'))->equal('status', 'active'))->objects;
        self::assertGreaterThan(2, \count(self::$contracts));
        self::$formOfThen = self::browser();
        self::$formOfThen->request('GET', self::path(1) . '/edit');
        self::$secondPageOfThen = (string) self::browser()->request('GET', '/contracts?sort=-ends_on')->filter('a[rel=next]')->attr('href');
    }

    public static function tearDownAfterClass(): void
    {
        self::$store->stop();
        unset($_SERVER['STORE_URL']);
    }

    public function testADryRunChangesNothing(): void
    {
        // WHEN
        $said = self::$store->apply('change', '--check', 1);

        // THEN
        self::$store->apply('definitions', '--check');
        self::assertStringContainsString('the field "ends_on" becomes "runs_until"', $said);
    }

    #[Depends('testADryRunChangesNothing')]
    public function testAFieldIsAddedInPlaceWhileAFormIsOpen(): void
    {
        // GIVEN
        $browser = self::browser();
        $browser->request('GET', self::path(0) . '/edit');
        self::assertCount(0, $browser->getCrawler()->filter('input[name="object[signed_on]"]'));

        // WHEN
        $changed = HttpClient::create()->request('PUT', RunningStore::URL . '/types/contract', ['json' => json_decode((string) file_get_contents(\dirname(__DIR__) . '/change/migrations/contract/01-signed_on.json'), true, flags: \JSON_THROW_ON_ERROR)]);

        // THEN
        self::assertSame(200, $changed->getStatusCode());
        $card = $browser->submitForm('Save', ['object[subject]' => 'A form from before.']);
        self::assertStringContainsString('A form from before.', $card->filter('dl')->text());
        $browser->request('GET', self::path(0) . '/edit');
        self::assertStringContainsString('2026-02-03', $browser->submitForm('Save', ['object[signed_on]' => '2026-02-03'])->filter('dl')->text());
        self::assertEverybodyReads();
    }

    #[Depends('testAFieldIsAddedInPlaceWhileAFormIsOpen')]
    public function testWhileContractsAreMigratedTheyAreReadAndNotWritten(): void
    {
        // GIVEN
        $browser = self::browser();
        $browser->request('GET', self::path(0) . '/edit');
        $migration = json_decode((string) file_get_contents(\dirname(__DIR__) . '/change/migrations/contract/02-runs_until.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($migration);

        // WHEN
        $started = HttpClient::create()->request('POST', RunningStore::URL . '/types/contract/migrations', ['json' => $migration]);

        // THEN
        self::assertSame(202, $started->getStatusCode());
        self::assertEverybodyReads();
        $form = $browser->submitForm('Save', ['object[subject]' => 'Typed while it was not possible.']);
        self::assertSame(409, $browser->getResponse()->getStatusCode());
        self::assertStringContainsString('Nothing can be saved at the moment', $form->filter('.notice')->text());
        self::assertSame('Typed while it was not possible.', $form->filter('input[name="object[subject]"]')->attr('value'));
        self::assertStringContainsString('Nothing can be saved at the moment', $browser->request('GET', '/contracts/new')->filter('.notice')->text());

        foreach ([[self::path(0) . '/delete', 'Delete it'], [self::path(0) . '/history/1', 'Restore this revision']] as [$path, $button]) {
            $browser->request('GET', $path);
            self::assertStringContainsString('everything can be read and nothing can be saved', $browser->submitForm($button)->filter('main')->text());
            self::assertSame(409, $browser->getResponse()->getStatusCode());
        }

        // Another type is written as always.
        $browser->request('GET', '/counterparties/' . self::$contracts[0]->text('counterparty') . '/edit');
        $browser->submitForm('Save', ['object[email]' => 'other@example.org']);
        self::assertSame(200, $browser->getResponse()->getStatusCode());
    }

    #[Depends('testWhileContractsAreMigratedTheyAreReadAndNotWritten')]
    public function testTheCommandWaitsForTheEnd(): void
    {
        // GIVEN
        $run = self::$store->runMigrations();

        // WHEN
        $said = self::$store->apply('change', '--yes');

        // THEN
        self::assertStringContainsString('now: wait for the migration of the type contract', $said);
        self::assertSame(0, $run->wait());
        self::assertEverybodyReads();
        self::$store->apply('change', '--check');
    }

    #[Depends('testTheCommandWaitsForTheEnd')]
    public function testAFormFromBeforeComesBackInTheFieldsOfNow(): void
    {
        // GIVEN
        $before = self::$contracts[1]->content;
        self::assertIsArray($before['payment']);

        // WHEN
        $form = self::$formOfThen->submitForm('Save', ['object[subject]' => 'Typed long ago.', 'object[payment][frequency]' => 'quarterly']);

        // THEN
        self::assertSame(409, self::$formOfThen->getResponse()->getStatusCode());
        self::assertStringContainsString('have changed while this form was open', $form->filter('.notice')->text());
        self::assertSame($before['ends_on'], $form->filter('input[name="object[runs_until]"]')->attr('value'));
        self::assertSame('4', $form->filter('input[name="object[payment][times_a_year]"]')->attr('value'));

        // WHEN
        $card = self::$formOfThen->submitForm('Save');

        // THEN
        self::assertSame(200, self::$formOfThen->getResponse()->getStatusCode());
        self::assertStringContainsString('Typed long ago.', $card->filter('dl')->text());
        $now = self::$reader->one(ObjectType::Contract, self::$contracts[1]->id, '*')->content;
        self::assertSame(['times_a_year' => 4, 'method' => $before['payment']['method']], $now['payment']);
        self::assertSame($before['ends_on'], $now['runs_until']);
    }

    #[Depends('testAFormFromBeforeComesBackInTheFieldsOfNow')]
    public function testOfTwoWithAFormFromBeforeTheSecondIsTold(): void
    {
        // GIVEN
        $second = self::browser();
        $second->request('GET', self::path(1) . '/edit');
        $before = self::$contracts[1]->content;
        $object = ['subject' => 'Typed long ago too.'] + array_filter($before, is_string(...)) + ['yearly_value' => '1', 'payment' => $before['payment']];

        // WHEN
        $second->request('POST', self::path(1) . '/edit', ['revision' => '1', 'object' => $object]);
        $form = $second->submitForm('Save');

        // THEN
        self::assertSame(409, $second->getResponse()->getStatusCode());
        self::assertSame(['Payment', 'Subject'], $form->filter('.notice tbody tr')->each(static fn(Crawler $row): string => $row->filter('td')->first()->text()));
        self::assertStringContainsString('times a year: 4', $form->filter('.notice tbody')->text());
    }

    #[Depends('testAFormFromBeforeComesBackInTheFieldsOfNow')]
    public function testAnOldRevisionIsShownWithTheNamesOfThen(): void
    {
        // WHEN
        $browser = self::browser();
        $first = $browser->request('GET', self::path(0) . '/history/1');

        // THEN
        self::assertStringContainsString('had other fields', $first->filter('.notice')->text());
        self::assertSame(self::$contracts[0]->text('ends_on'), $first->filter('tr:contains("Ends on") td')->eq(1)->text());
        self::assertStringContainsString('frequency:', $first->filter('tr:contains("Payment") td')->eq(1)->text());
        self::assertStringContainsString('times a year:', $first->filter('tr:contains("Payment") td')->eq(2)->text());
        self::assertCount(0, $first->filter('main button'));

        // WHEN what the migration made of it is kept beside it
        $browser->request('GET', self::path(1) . '/history/1');
        $card = $browser->submitForm('Restore this revision');

        // THEN
        self::assertSame(200, $browser->getResponse()->getStatusCode());
        self::assertStringContainsString(self::$contracts[1]->text('subject'), $card->filter('dl')->text());
    }

    #[Depends('testTheCommandWaitsForTheEnd')]
    public function testAListFromBeforeBeginsAgain(): void
    {
        // WHEN
        $list = self::browser()->request('GET', self::$secondPageOfThen);

        // THEN
        self::assertStringContainsString('beginning of the list again', $list->filter('.notice')->text());
        self::assertCount(50, $list->filter('tbody tr'));
        self::assertStringContainsString('↓', $list->filter('th:contains("Until")')->text());
    }

    #[Depends('testTheCommandWaitsForTheEnd')]
    public function testTheRegisterCanGrowAfterwards(): void
    {
        // WHEN
        $objects = RunningStore::command(['command' => 'register:generate', '--counterparties' => '130']);

        // THEN
        self::assertMatchesRegularExpression('/\d+ objects are there/', $objects);
        $contracts = [];

        foreach (new GeneratedRegister(130, 1)->batches() as $batch) {
            foreach ($batch as $one) {
                if ($one->type === ObjectType::Contract) {
                    $contracts[] = $one->id->value;
                }
            }
        }

        self::assertCount(\count($contracts), self::$reader->some(ObjectType::Contract, $contracts, 'runs_until'));
    }

    /** The lists, a card and its history, as they are asked for from before the change too. */
    private static function assertEverybodyReads(): void
    {
        foreach (ReadingProfile::cases() as $profile) {
            $browser = self::browser($profile);

            foreach (['/', '/contracts', '/contracts?status=active&sort=-ends_on&ends_until=2050-01-01', '/counterparties/' . self::$contracts[0]->text('counterparty'), self::path(0), self::path(0) . '/history', self::path(0) . '/history/1'] as $path) {
                $page = $browser->request('GET', $path);

                if ($profile !== ReadingProfile::UnitStaff || !str_starts_with($path, '/counterparties/')) {
                    self::assertSame(200, $browser->getResponse()->getStatusCode(), $profile->value . ' ' . $path);
                    self::assertGreaterThan(0, $page->filter('tbody tr, dl dd')->count());
                }
            }

            self::assertStringContainsString(self::$contracts[0]->text('ends_on'), $browser->request('GET', self::path(0))->filter('dl')->text());
        }
    }

    private static function path(int $contract): string
    {
        return '/contracts/' . self::$contracts[$contract]->id;
    }

    private static function browser(ReadingProfile $profile = ReadingProfile::Everything): HttpKernelBrowser
    {
        $browser = new HttpKernelBrowser(new Kernel('test', true), ['HTTP_ORIGIN' => 'http://localhost']);
        $browser->followRedirects();

        foreach (RunningStore::chosen($profile) as $name => $value) {
            $browser->getCookieJar()->set(new Cookie($name, $value));
        }

        return $browser;
    }
}
