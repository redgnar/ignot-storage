<?php

declare(strict_types=1);

namespace ContractRegister\Tests;

use ContractRegister\Kernel;
use ContractRegister\Store\Filter;
use ContractRegister\Store\ObjectId;
use ContractRegister\Store\ObjectType;
use ContractRegister\Store\Reading;
use ContractRegister\Store\ReadingProfile;
use ContractRegister\Store\StoreAccess;
use ContractRegister\Store\StoredObject;
use ContractRegister\Store\StoreReader;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class ProfilesTest extends TestCase
{
    private static RunningStore $store;

    /** Of the employee who is chosen. */
    private static string $unit;

    /** A counterparty of that unit with everything that is personal, and one of another unit. */
    private static StoredObject $ours;
    private static StoredObject $theirs;

    public static function setUpBeforeClass(): void
    {
        self::$store = RunningStore::filled();
        self::$unit = self::reader()->one(ObjectType::Employee, RunningStore::chosen(ReadingProfile::Auditor)['employee'], 'unit')->text('unit');
        $theirs = self::reader()->page(ObjectType::Counterparty, '*', new Filter()->equal('kind', 'company'))->objects;
        self::$theirs = array_values(array_filter($theirs, static fn(StoredObject $one): bool => $one->text('unit') !== self::$unit))[0];
        self::$ours = self::counterparty(['kind' => 'person', 'name' => 'Qwertz', 'first_name' => 'Yxcvb', 'born_on' => '1971-08-23', 'email' => 'qwertz@example.org', 'phones' => [['number' => '+48 555 0199', 'note' => 'After noon.']]]);
    }

    public static function tearDownAfterClass(): void
    {
        self::$store->stop();
        unset($_SERVER['STORE_URL']);
    }

    #[TestWith(['/'])]
    #[TestWith(['/contracts?status=active'])]
    #[TestWith(['/counterparties/new'])]
    public function testWhoeverHasChosenNothingIsAskedFirst(string $path): void
    {
        // WHEN
        $answers = array_map(static fn(array $cookies): Response => new Kernel('test', true)->handle(Request::create($path, cookies: $cookies)), [
            [], ['profile' => 'auditor'], array_diff_key(RunningStore::chosen(ReadingProfile::Auditor), ['profile' => true]), ['profile' => 'everybody'] + RunningStore::chosen(ReadingProfile::Auditor),
        ]);

        // THEN
        self::assertSame(array_fill(0, 4, [303, '/employee?back=' . $path]), array_map(static fn(Response $answer): array => [$answer->getStatusCode(), rawurldecode((string) $answer->headers->get('Location'))], $answers));
    }

    public function testTheProfileIsChosenWithTheEmployee(): void
    {
        // GIVEN
        $employee = RunningStore::chosen(ReadingProfile::Auditor)['employee'];
        $choose = static fn(string $profile): Response => new Kernel('test', true)->handle(Request::create('/employee', 'POST', ['employee' => $employee, 'profile' => $profile], server: ['HTTP_ORIGIN' => 'http://localhost']));

        // WHEN
        $chosen = $choose('auditor');

        // THEN
        self::assertSame(['employee' => $employee, 'profile' => 'auditor'], array_diff_key(array_column(array_map(static fn($cookie): array => [$cookie->getName(), $cookie->getValue()], $chosen->headers->getCookies()), 1, 0), ['employee_name' => true]));
        self::assertSame(400, $choose('everybody')->getStatusCode());

        // Whoever sees one unit can still become somebody of another.
        $all = self::page('/employee', ReadingProfile::Everything)->filter('select[name=employee] option')->count();
        self::assertCount($all, self::page('/employee', ReadingProfile::UnitStaff)->filter('select[name=employee] option'));
    }

    public function testTheStaffOfAUnitSeeWhatBelongsToIt(): void
    {
        // GIVEN
        $ours = static fn(ObjectType $type): int => \count(self::reader()->page($type, 'unit', new Filter()->equal('unit', self::$unit), limit: 100)->objects);

        // WHEN
        $counterparties = self::all('/', ReadingProfile::UnitStaff);
        $contracts = self::all('/contracts', ReadingProfile::UnitStaff);
        $card = self::page('/counterparties/' . self::$ours->id, ReadingProfile::UnitStaff);

        // THEN
        self::assertSame([$ours(ObjectType::Counterparty), $ours(ObjectType::Contract)], [\count($counterparties), \count($contracts)]);
        self::assertGreaterThan(1, \count($contracts));
        self::assertSame('Yxcvb Qwertz', $card->filter('h1')->text());
        self::assertSame(
            ['Born on' => '1971 (masked)', 'E-mail' => '….org (masked)', 'Phone' => '…0199 (masked) · After noon.'],
            array_intersect_key(array_combine($card->filter('dt')->each(static fn(Crawler $one): string => $one->text()), $card->filter('dd')->each(static fn(Crawler $one): string => $one->text())), ['Born on' => 1, 'E-mail' => 1, 'Phone' => 1]),
        );
        self::assertSame([], $card->filter('a[href$="/edit"], a[href$="/delete"], a[href$="/erase"], a[href*="/new"]')->each(static fn(Crawler $link): string => $link->text()));

        foreach (['/counterparties/' . self::$theirs->id, '/counterparties/' . self::$theirs->id . '/history', '/counterparties/' . self::$theirs->id . '/history/1', '/addresses'] as $path) {
            self::page($path, ReadingProfile::UnitStaff, 404);
        }
    }

    public function testANameIsFoundByAPartOfItAmongWhatIsSeen(): void
    {
        // GIVEN
        self::counterparty(['kind' => 'person', 'name' => 'Żółwiński', 'first_name' => 'Ewa']);
        self::counterparty(['kind' => 'person', 'name' => 'Zolwinska', 'first_name' => 'Ola', 'unit' => self::$theirs->text('unit')]);
        $found = static fn(ReadingProfile $profile): array => self::page('/?name=' . rawurlencode('ÓŁWIŃ'), $profile)->filter('tbody tr td:first-child')->each(static fn(Crawler $cell): string => $cell->text());

        // THEN
        self::assertEqualsCanonicalizing(['Ewa Żółwiński', 'Ola Zolwinska'], $found(ReadingProfile::Everything));
        self::assertSame(['Ewa Żółwiński'], $found(ReadingProfile::UnitStaff));
        self::assertCount(0, self::page('/', ReadingProfile::Auditor)->filter('input[name=name]'));
    }

    public function testAContractWithACounterpartyOfAnotherUnitDoesNotNameThem(): void
    {
        // GIVEN
        $category = self::reader()->page(ObjectType::ContractCategory, 'name', limit: 1)->objects[0]->id;
        $contract = self::store('contract', ['number' => 'P/1', 'counterparty' => self::$theirs->id, 'unit' => self::$unit, 'category' => $category, 'status' => 'active', 'starts_on' => '2026-01-01']);

        foreach (['/contracts/' . $contract, '/contracts?number=P/1'] as $path) {
            // WHEN
            $page = self::page($path, ReadingProfile::UnitStaff);

            // THEN
            self::assertStringContainsString('of another unit', $page->filter('main')->text());
            self::assertStringNotContainsString(self::$theirs->text('name'), $page->html());
        }
    }

    public function testAnAuditorSeesEveryUnitAndNobody(): void
    {
        // GIVEN
        $people = [];
        $counterparties = 0;

        foreach (['counterparty' => ['name', 'first_name', 'born_on', 'tax_number', 'email'], 'employee' => ['last_name', 'email']] as $type => $fields) {
            $cursor = '';

            do {
                $page = self::reader()->page(ObjectType::from($type), '*', cursor: $cursor, limit: 100);
                $cursor = $page->next ?? '';

                foreach ($page->objects as $one) {
                    $counterparties += $type === 'counterparty' ? 1 : 0;
                    $people = [...$people, ...array_filter(array_map($one->text(...), $fields), static fn(string $value): bool => \strlen($value) > 3)];
                }
            } while ($cursor !== '');
        }

        $contract = self::reader()->page(ObjectType::Issue, 'contract', limit: 1)->objects[0]->text('contract');
        $path = '/counterparties/' . self::$ours->id;

        // WHEN
        $pages = array_map(static fn(string $path): Crawler => self::page($path, ReadingProfile::Auditor), ['/', '/contracts', '/contracts/' . $contract, $path, $path . '/history', $path . '/history/1', '/contracts/' . $contract . '/history/1']);

        // THEN
        self::assertCount($counterparties, self::all('/', ReadingProfile::Auditor));
        self::assertStringContainsString('Issues', $pages[2]->filter('main')->text());

        foreach ($pages as $number => $page) {
            // The one who looks is named above every page.
            $text = $page->filter('main')->html();
            self::assertSame([], array_values(array_filter(array_unique($people), static fn(string $value): bool => str_contains($text, $value))), (string) $number);
        }

    }

    #[TestWith(['name'])]
    #[TestWith(['-name'])]
    public function testAListAsAnotherProfileAskedForItIsShownWithoutWhatThisOneCannotAsk(string $sort): void
    {
        // GIVEN
        $rows = static fn(string $path): array => self::page($path, ReadingProfile::Auditor)->filter('tbody tr')->each(static fn(Crawler $row): string => $row->text());

        // WHEN
        $shown = $rows(\sprintf('/?sort=%s&name=B&kind=company&cursor=x', $sort));

        // THEN
        self::assertSame($rows('/?kind=company'), $shown);
        self::assertGreaterThan(1, \count($shown));
        self::page('/?sort=price', ReadingProfile::Auditor, 400);
    }

    public function testARevisionSaysThatMaskedValuesAreNotCompared(): void
    {
        // GIVEN
        $one = self::counterparty(['kind' => 'person', 'name' => 'Asdf', 'phones' => [['number' => '+48 111 0199']]]);
        self::store('counterparty', ['unit' => self::$unit, 'kind' => 'person', 'name' => 'Asdf', 'phones' => [['number' => '+48 222 0199']]], $one->id);
        $path = '/counterparties/' . $one->id . '/history/1';

        // WHEN
        $masked = self::page($path, ReadingProfile::UnitStaff);
        $whole = self::page($path, ReadingProfile::Everything);

        // THEN
        self::assertStringContainsString('Masked values are not compared', $masked->filter('main')->text());
        self::assertStringNotContainsString('Masked', $whole->filter('main')->text());
        self::assertSame([0, 1], [$masked->filter('.differs')->count(), $whole->filter('.differs')->count()]);
    }

    #[TestWith([ReadingProfile::UnitStaff])]
    #[TestWith([ReadingProfile::Auditor])]
    public function testNothingIsChangedByWhoeverDoesNotSeeEverything(ReadingProfile $profile): void
    {
        // GIVEN
        $path = '/counterparties/' . self::$ours->id;
        $before = self::reader()->one(ObjectType::Counterparty, self::$ours->id, '*');

        foreach (['/counterparties/new', $path . '/edit', $path . '/delete', $path . '/erase', $path . '/handover'] as $form) {
            // THEN
            self::assertStringContainsString('does not show everything', self::page($form, $profile, 403)->filter('main')->text());
        }

        foreach ([$path . '/edit', $path . '/delete', $path . '/erase', $path . '/history/1', $path . '/handover', '/counterparties/' . ObjectId::new()->value . '/edit'] as $sent) {
            // THEN
            self::page($sent, $profile, 403, 'POST');
        }

        self::assertEquals($before, self::reader()->one(ObjectType::Counterparty, self::$ours->id, '*'));
        self::assertCount(0, self::page($path . '/history/1', $profile)->filter('main form'));
    }

    /** Otherwise a form would lose something of what it saves. */
    public function testTheProfileOfTheFormsShowsEveryField(): void
    {
        $names = static fn(array $fields): array => array_map(static fn(mixed $field): mixed => \is_array($field) ? [$field['name'] ?? null, $field['masked'] ?? false, array_column((array) ($field['fields'] ?? ((array) ($field['of'] ?? []))['fields'] ?? []), 'name')] : null, $fields);

        $files = glob(\dirname(__DIR__) . '/definitions/types/*.json');
        self::assertIsArray($files);
        self::assertCount(9, $files);

        foreach ($files as $file) {
            $type = json_decode((string) file_get_contents($file), true, flags: \JSON_THROW_ON_ERROR);
            self::assertIsArray($type);
            self::assertIsArray($type['fields']);
            self::assertIsString($type['name']);

            // WHEN
            $shown = HttpClient::create()->request('GET', RunningStore::URL . '/types/' . $type['name'], ['auth_bearer' => self::access()->token()])->toArray()['definition'];

            // THEN
            self::assertIsArray($shown);
            self::assertIsArray($shown['fields']);
            self::assertSame($names($type['fields']), $names($shown['fields']), $type['name']);
        }
    }

    /** @param array<string, mixed> $content */
    private static function counterparty(array $content): StoredObject
    {
        $id = self::store('counterparty', $content + ['unit' => self::$unit]);

        return self::reader()->one(ObjectType::Counterparty, $id, '*');
    }

    /** @param array<string, mixed> $content */
    private static function store(string $type, array $content, ?string $written = null): string
    {
        $id = $written ?? ObjectId::new()->value;
        $response = HttpClient::create()->request('PUT', RunningStore::URL . \sprintf('/objects/%s/%s', $type, $id), ['headers' => ['Content-Type' => 'application/json', 'Caller-Identity' => 'test'], 'body' => json_encode($content, \JSON_THROW_ON_ERROR)]);
        self::assertSame($written === null ? 201 : 204, $response->getStatusCode(), $response->getContent(false));

        return $id;
    }

    /** @return list<string> the rows of every page of a list */
    private static function all(string $path, ReadingProfile $profile): array
    {
        $rows = [];

        while ($path !== null) {
            $page = self::page($path, $profile);
            $rows = [...$rows, ...$page->filter('tbody tr')->each(static fn(Crawler $row): string => $row->text())];
            $next = $page->filter('a[rel=next]');
            $path = $next->count() === 0 ? null : (string) $next->attr('href');
        }

        return $rows;
    }

    private static function page(string $path, ReadingProfile $profile, int $status = 200, string $method = 'GET'): Crawler
    {
        $response = new Kernel('test', true)->handle(Request::create($path, $method, ['revision' => '1'], RunningStore::chosen($profile), server: ['HTTP_ORIGIN' => 'http://localhost']));
        self::assertSame($status, $response->getStatusCode(), $path);

        return new Crawler((string) $response->getContent(), 'http://localhost' . $path);
    }

    private static function reader(): StoreReader
    {
        return new StoreReader(new RetryableHttpClient(HttpClient::createForBaseUri(RunningStore::URL)), self::access());
    }

    private static function access(): StoreAccess
    {
        return new StoreAccess(HttpClient::createForBaseUri(RunningStore::URL, ['headers' => ['Content-Type' => 'application/json']]), new ArrayAdapter(), new ReadsAs(new Reading(ReadingProfile::Everything)));
    }
}
