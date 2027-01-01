<?php

declare(strict_types=1);

namespace ContractRegister\Tests;

use ContractRegister\Kernel;
use ContractRegister\Store\Batch;
use ContractRegister\Store\Caller;
use ContractRegister\Store\Filter;
use ContractRegister\Store\NewObject;
use ContractRegister\Store\ObjectId;
use ContractRegister\Store\ObjectType;
use ContractRegister\Store\ReadingProfile;
use ContractRegister\Store\StoreAccess;
use ContractRegister\Store\StoreClient;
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
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class HandoverTest extends TestCase
{
    private static RunningStore $store;

    /** @var list<StoredObject> */
    private static array $units;

    private static string $category;

    public static function setUpBeforeClass(): void
    {
        self::$store = RunningStore::filled();
        self::$units = self::reader()->page(ObjectType::Unit, 'name', sort: 'name', limit: 100)->objects;
        self::$category = self::reader()->page(ObjectType::ContractCategory, 'name', limit: 1)->objects[0]->id;
    }

    public static function tearDownAfterClass(): void
    {
        self::$store->stop();
        unset($_SERVER['STORE_URL']);
    }

    protected function setUp(): void
    {
        FailingWrites::$writes = FailingWrites::$failing = 0;
        FailingWrites::$meanwhile = null;
        FailingWrites::$isStoreAway = false;
    }

    /** At a thousand the counterparty does not fit into the request with the last contracts. */
    #[TestWith([0, 1])]
    #[TestWith([999, 1])]
    #[TestWith([1000, 2])]
    public function testACounterpartyGoesWithTheContractsOfTheirUnit(int $contracts, int $requests): void
    {
        // GIVEN
        [$from, $to, $other] = self::$units;
        $id = self::counterparty($contracts, $from->id);
        $stays = self::contracts($id, $other->id, 1);
        $contact = self::employeeOf($to->id);

        // WHEN
        $question = self::page($id);
        $answer = self::send($id, ['unit' => $to->id, 'contact' => $contact, 'revision' => '1']);

        // THEN
        self::assertStringContainsString($contracts === 0 ? '1, which stay there' : $contracts . ', which go along', $question->filter('dl')->text());
        self::assertSame([303, '/counterparties/' . $id], [$answer->getStatusCode(), $answer->headers->get('Location')]);
        self::assertSame($requests, FailingWrites::$writes);
        $moved = self::reader()->one(ObjectType::Counterparty, $id, '*');
        self::assertSame([$to->id, $contact, "O'Neil"], [$moved->text('unit'), $moved->text('contact'), $moved->text('name')]);
        self::assertSame([0, $contracts, 1], array_map(static fn(StoredObject $unit): int => self::contractsOf($id, $unit->id), [$from, $to, $other]));
        self::assertSame(1, self::reader()->one(ObjectType::Contract, $stays[0], 'unit')->revision);
    }

    public function testWhatHasGoneIsSaidWhenItBreaksOffAndTheRestCanFollow(): void
    {
        // GIVEN
        [$from, $to] = self::$units;
        $id = self::counterparty(1001, $from->id);
        FailingWrites::$failing = 2;

        // WHEN
        $answer = self::send($id, ['unit' => $to->id, 'revision' => '1']);

        // THEN
        $page = new Crawler((string) $answer->getContent(), 'http://localhost');
        self::assertSame(409, $answer->getStatusCode());
        self::assertStringContainsString('gone to the new unit: 1000.', $page->filter('.notice')->text());
        self::assertStringContainsString('The store answered with 500.', $page->filter('.notice')->text());
        self::assertStringContainsString('1, which go along', $page->filter('dl')->text());
        self::assertStringContainsString('1000, which stay there', $page->filter('dl')->text());
        self::assertSame($to->id, $page->filter('select[name=unit] option[selected]')->attr('value'));
        self::assertSame([1, 1000], [self::contractsOf($id, $from->id), self::contractsOf($id, $to->id)]);
        self::assertSame($from->id, self::reader()->one(ObjectType::Counterparty, $id, 'unit')->text('unit'));

        // WHEN
        $again = self::send($id, ['unit' => $to->id, 'revision' => (string) $page->filter('input[name=revision]')->attr('value')]);

        // THEN
        self::assertSame(303, $again->getStatusCode());
        self::assertSame([0, 1001], [self::contractsOf($id, $from->id), self::contractsOf($id, $to->id)]);
        self::assertSame($to->id, self::reader()->one(ObjectType::Counterparty, $id, 'unit')->text('unit'));
    }

    public function testWhatHasGoneIsSaidAlsoWhenTheStoreGoesAway(): void
    {
        // GIVEN
        [$from, $to] = self::$units;
        $id = self::counterparty(1001, $from->id);
        FailingWrites::$meanwhile = static fn(): bool => FailingWrites::$isStoreAway = FailingWrites::$writes === 2;

        // WHEN
        $answer = self::send($id, ['unit' => $to->id, 'revision' => '1']);

        // THEN
        self::assertSame(503, $answer->getStatusCode());
        self::assertStringContainsString('gone to the new unit for certain: 1000.', (string) $answer->getContent());
        self::assertSame([1, 1000], [self::contractsOf($id, $from->id), self::contractsOf($id, $to->id)]);
    }

    public function testAContractThatSomebodyChangesMeanwhileIsNotWrittenOver(): void
    {
        // GIVEN
        [$from, $to] = self::$units;
        $id = self::counterparty(0, $from->id);
        $contract = self::contracts($id, $from->id, 2)[0];
        FailingWrites::$meanwhile = static function () use ($contract): void {
            $theirs = ['subject' => 'Theirs'] + self::reader()->one(ObjectType::Contract, $contract, '*')->content;
            self::http()->request('PUT', '/objects/contract/' . $contract, ['json' => $theirs, 'headers' => ['Caller-Identity' => 'somebody']])->getHeaders();
        };

        // WHEN
        $answer = self::send($id, ['unit' => $to->id, 'revision' => '1']);

        // THEN
        self::assertSame(409, $answer->getStatusCode());
        self::assertStringContainsString('Somebody changed it, or one of the contracts, meanwhile.', (string) $answer->getContent());
        self::assertSame(['Theirs', $from->id], [self::reader()->one(ObjectType::Contract, $contract, '*')->text('subject'), self::reader()->one(ObjectType::Contract, $contract, '*')->text('unit')]);
        self::assertSame([2, 0], [self::contractsOf($id, $from->id), self::contractsOf($id, $to->id)]);
    }

    public function testAFormThatIsSentTwiceHandsOverOnce(): void
    {
        // GIVEN
        [$from, $to] = self::$units;
        $id = self::counterparty(1, $from->id);
        $form = ['unit' => $to->id, 'contact' => self::employeeOf($to->id), 'revision' => '1'];
        self::send($id, $form);

        // WHEN
        $again = self::send($id, $form);

        // THEN
        self::assertSame([303, '/counterparties/' . $id, 1], [$again->getStatusCode(), $again->headers->get('Location'), FailingWrites::$writes]);
    }

    #[TestWith(['', '', 1, 'Say which unit'])]
    #[TestWith(['from', '', 1, 'with this unit already'])]
    #[TestWith(['to', 'from', 1, 'somebody of the new unit'])]
    #[TestWith(['to', '', 2, 'Somebody changed the counterparty'])]
    public function testAHandoverThatMakesNoSenseIsNotBegun(string $unit, string $contactOf, int $revision, string $reason): void
    {
        // GIVEN
        $units = ['from' => self::$units[0]->id, 'to' => self::$units[1]->id];
        $id = self::counterparty(1, $units['from']);

        // WHEN
        $answer = self::send($id, ['unit' => $units[$unit] ?? '', 'contact' => $contactOf === '' ? '' : self::employeeOf($units[$contactOf]), 'revision' => (string) $revision]);

        // THEN
        self::assertSame([422, 0], [$answer->getStatusCode(), FailingWrites::$writes]);
        self::assertSame([$reason], array_filter([$reason], static fn(string $one): bool => str_contains((string) $answer->getContent(), $one)));
    }

    /** @return string the id of a new one with so many contracts of their unit */
    private static function counterparty(int $contracts, string $unit): string
    {
        $id = ObjectId::new();
        self::client()->create(new Batch(new NewObject(ObjectType::Counterparty, $id, ['kind' => 'person', 'name' => "O'Neil", 'first_name' => 'Anna', 'unit' => $unit])), new Caller('test'));
        self::contracts($id->value, $unit, $contracts);

        return $id->value;
    }

    /** @return list<string> their ids */
    private static function contracts(string $counterparty, string $unit, int $count): array
    {
        $contracts = array_map(static fn(): NewObject => new NewObject(ObjectType::Contract, ObjectId::new(), [
            'counterparty' => $counterparty, 'unit' => $unit, 'category' => self::$category, 'status' => 'draft', 'starts_on' => '2026-01-01',
        ]), array_fill(0, $count, null));
        self::client()->create(new Batch(...$contracts), new Caller('test'));

        return array_map(static fn(NewObject $one): string => $one->id->value, $contracts);
    }

    private static function contractsOf(string $counterparty, string $unit): int
    {
        $count = 0;
        $cursor = '';

        do {
            $page = self::reader()->page(ObjectType::Contract, 'unit', new Filter()->equal('counterparty', $counterparty)->equal('unit', $unit), cursor: $cursor, limit: 100);
            $count += \count($page->objects);
            $cursor = $page->next ?? '';
        } while ($cursor !== '');

        return $count;
    }

    private static function employeeOf(string $unit): string
    {
        return self::reader()->page(ObjectType::Employee, 'unit', new Filter()->equal('unit', $unit), limit: 1)->objects[0]->id;
    }

    private static function page(string $id): Crawler
    {
        $answer = new Kernel('test', true)->handle(Request::create(\sprintf('/counterparties/%s/handover', $id), cookies: RunningStore::chosen(ReadingProfile::Everything)));

        return new Crawler((string) $answer->getContent(), 'http://localhost');
    }

    /** @param array<string, string> $typed */
    private static function send(string $id, array $typed): Response
    {
        return new Kernel('test', true)->handle(Request::create(\sprintf('/counterparties/%s/handover', $id), 'POST', $typed, RunningStore::chosen(ReadingProfile::Everything), server: ['HTTP_ORIGIN' => 'http://localhost']));
    }

    private static function http(): HttpClientInterface
    {
        return new RetryableHttpClient(HttpClient::createForBaseUri(RunningStore::URL, ['headers' => ['Content-Type' => 'application/json']]));
    }

    private static function client(): StoreClient
    {
        return new StoreClient(self::http());
    }

    private static function reader(): StoreReader
    {
        return new StoreReader(self::http(), new StoreAccess(self::http(), new ArrayAdapter(), new ReadsAs()));
    }
}
