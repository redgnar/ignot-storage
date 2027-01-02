<?php

declare(strict_types=1);

namespace ContractRegister\Tests;

use ContractRegister\Kernel;
use ContractRegister\Store\Change;
use ContractRegister\Store\Filter;
use ContractRegister\Store\ObjectId;
use ContractRegister\Store\ObjectType;
use ContractRegister\Store\ReadingProfile;
use ContractRegister\Store\StoreAccess;
use ContractRegister\Store\StoredObject;
use ContractRegister\Store\StoreReader;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Component\HttpKernel\HttpKernelBrowser;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class WorkingTest extends TestCase
{
    private const array PERSON = ['object[kind]' => 'person', 'object[name]' => "O'Neil <b>", 'object[first_name]' => 'Anna'];

    private static RunningStore $store;
    private static StoreAccess $access;

    public static function setUpBeforeClass(): void
    {
        self::$store = RunningStore::filled();
        self::$access = new StoreAccess(HttpClient::createForBaseUri(RunningStore::URL, ['headers' => ['Content-Type' => 'application/json']]), new ArrayAdapter(), new ReadsAs());
    }

    public static function tearDownAfterClass(): void
    {
        self::$store->stop();
        unset($_SERVER['STORE_URL']);
    }

    public function testWhoeverWantsToWriteSaysWhoTheyAre(): void
    {
        // GIVEN
        $browser = self::browser();
        $question = $browser->request('GET', '/counterparties/new');
        $employee = $question->filter('select[name=employee] option')->eq(1);

        // WHEN
        $page = $browser->submitForm('That is me', ['employee' => (string) $employee->attr('value')]);

        // THEN
        self::assertSame('New counterparty', $page->filter('h1')->text());
        $name = explode(' ', explode(',', $employee->text())[0]);
        self::assertStringContainsString(\sprintf('You are %s %s.', $name[1], $name[0]), $page->filter('header')->text());
    }

    public function testNothingTypedIsLostWhenNobodyIsChosenAnyMore(): void
    {
        // GIVEN
        $browser = self::somebody();
        $browser->request('GET', '/counterparties/new');
        $browser->getCookieJar()->clear();

        // WHEN
        $page = $browser->submitForm('Save', self::PERSON);

        // THEN
        self::assertSame(403, $browser->getResponse()->getStatusCode());
        self::assertStringContainsString('not known who you are', $page->filter('.notice')->text());
        self::assertSame("O'Neil <b>", $page->filter('input[name="object[name]"]')->attr('value'));
        self::assertSame(404, self::store('GET', '/objects/counterparty/' . self::id($page))->getStatusCode());
    }

    #[TestWith([null])]
    #[TestWith(['null'])]
    #[TestWith(['http://elsewhere.example'])]
    public function testAFormOfAnotherSiteIsRefused(?string $origin): void
    {
        // GIVEN
        $browser = self::somebody();
        $id = self::counterparty();

        // WHEN
        $browser->setServerParameters($origin === null ? [] : ['HTTP_ORIGIN' => $origin]);
        $browser->request('POST', \sprintf('/counterparties/%s/erase', $id), ['revision' => '1']);

        // THEN
        self::assertSame(403, $browser->getResponse()->getStatusCode());
        self::assertSame(200, self::store('GET', '/objects/counterparty/' . $id)->getStatusCode());
    }

    #[TestWith(['//elsewhere.example'])]
    #[TestWith(['/\elsewhere.example'])]
    #[TestWith(['https://elsewhere.example/'])]
    #[TestWith(["/\t/elsewhere.example"])]
    public function testTheChoiceLeadsBackToThesePagesOnly(string $back): void
    {
        // GIVEN
        $browser = self::browser();
        $employee = $browser->request('GET', '/employee')->filter('select[name=employee] option')->eq(1)->attr('value');
        $browser->followRedirects(false);

        // WHEN
        $browser->request('POST', '/employee', ['employee' => $employee, 'profile' => ReadingProfile::Auditor->value, 'back' => $back]);

        // THEN
        self::assertSame('/', $browser->getResponse()->headers->get('Location'));
    }

    public function testACounterpartyIsCreatedWithAllTheyHave(): void
    {
        // GIVEN
        $browser = self::somebody();
        $new = $browser->request('GET', '/counterparties/new');
        $other = self::reader()->page(ObjectType::Counterparty, 'name', sort: 'name', limit: 1)->objects[0];
        $object = [
            'kind' => 'person', 'name' => "O'Neil <b>", 'first_name' => 'Anna', 'born_on' => '1980-02-29', 'known_since' => '2026-01-01',
            'unit' => self::option($new, 'unit', 5), 'contact' => self::option($new, 'contact', 2),
            'phones' => [['number' => '', 'note' => ''], ['number' => '+48 000 1', 'note' => 'Until 4 pm.']],
            'tags' => ['', 'local'],
            'relations' => [['kind' => 'guarantor', 'find' => $other->text('name'), 'since' => '2026-02-01']],
        ];

        // WHEN
        $asked = $browser->request('POST', self::action($new), ['revision' => '0', 'object' => $object]);

        // THEN
        self::assertSame(422, $browser->getResponse()->getStatusCode());
        self::assertStringContainsString('Choose one', $asked->filter('[id="relations/0/other"] .finding')->text());

        // WHEN
        $browser->submitForm('Save', ['object[relations][0][other]' => $other->id]);

        // THEN
        self::assertSame("Anna O'Neil <b>", $browser->getCrawler()->filter('h1')->text());
        $stored = self::reader()->one(ObjectType::Counterparty, self::id($new), '*');
        unset($object['relations'][0]['find']);
        $expected = ['phones' => [$object['phones'][1]], 'tags' => ['local'], 'relations' => [['kind' => 'guarantor', 'other' => $other->id, 'since' => '2026-02-01']], 'tax_number' => null, 'email' => null] + $object;
        self::assertEquals($expected, $stored->content);
        self::assertSame('employee/' . $browser->getCookieJar()->get('employee')?->getValue(), $stored->changed->by);
    }

    public function testAFormThatIsSentTwiceMakesOneObject(): void
    {
        // GIVEN
        $browser = self::somebody();
        $new = $browser->request('GET', '/counterparties/new');
        $form = $new->selectButton('Save')->form(self::PERSON + ['object[unit]' => self::option($new, 'unit', 5)]);

        // WHEN
        $browser->submit($form);
        $first = $browser->getRequest()->getUri();
        $browser->submit($form);

        // THEN
        self::assertSame($first, $browser->getRequest()->getUri());
        self::assertSame(1, self::reader()->one(ObjectType::Counterparty, self::id($new), '*')->revision);
    }

    public function testWhatIsWrongIsSaidAtItsFieldAndWhatWasTypedStays(): void
    {
        // GIVEN
        $browser = self::somebody();
        $browser->request('GET', '/counterparties/new');

        // WHEN the first row of phones is left empty
        $page = $browser->submitForm('Save', self::PERSON + ['object[tags][0]' => str_repeat('x', 31), 'object[phones][1][note]' => 'Ask for Jan.']);

        // THEN
        self::assertSame(422, $browser->getResponse()->getStatusCode());
        self::assertStringContainsString('has to have a value', $page->filter('[id="unit"] .finding')->text());
        self::assertStringContainsString('has to have a value', $page->filter('[id="phones/0/number"] .finding')->text());
        self::assertStringContainsString('more than 30 characters', $page->filter('[id="tags/0"] .finding')->text());
        self::assertSame('Ask for Jan.', $page->filter('input[name="object[phones][0][note]"]')->attr('value'));
        self::assertSame("O'Neil <b>", $page->filter('input[name="object[name]"]')->attr('value'));
        self::assertCount(3, $page->filter('.notice li'));
    }

    /** @param array<string, string> $typed */
    #[TestWith([['kind' => 'company', 'name' => 'Bakery'], 'tax_number'])]
    #[TestWith([['kind' => 'company', 'name' => 'Bakery', 'tax_number' => '1', 'born_on' => '1980-01-01'], 'born_on'])]
    #[TestWith([['kind' => 'person', 'name' => 'Nowak'], 'first_name'])]
    #[TestWith([['kind' => 'person', 'name' => 'Nowak', 'first_name' => 'Jan', 'tax_number' => '1'], 'tax_number'])]
    public function testWhatOnlyOneKindOfCounterpartyNeedsIsChecked(array $typed, string $field): void
    {
        // GIVEN
        $browser = self::somebody();
        $new = $browser->request('GET', '/counterparties/new');

        // WHEN
        $page = $browser->request('POST', self::action($new), ['revision' => '0', 'object' => $typed]);

        // THEN
        self::assertSame(422, $browser->getResponse()->getStatusCode());
        self::assertCount(1, $page->filter('.finding'));
        self::assertCount(1, $page->filter(\sprintf('[id="%s"] .finding', $field)));
    }

    public function testAContractIsCreatedAndChanged(): void
    {
        // GIVEN
        $browser = self::somebody();
        $counterparty = self::counterparty();
        $browser->request('GET', '/counterparties/' . $counterparty);
        $new = $browser->clickLink('New contract');

        // WHEN
        $browser->submitForm('Save', [
            'object[status]' => 'active', 'object[number]' => 'T/1', 'object[unit]' => self::option($new, 'unit', 5), 'object[category]' => self::option($new, 'category', 1),
            'object[starts_on]' => '2026-01-01', 'object[yearly_value]' => '1200.50', 'object[payment][frequency]' => 'monthly', 'object[payment][method]' => 'transfer',
        ]);

        // THEN
        self::assertSame('Contract T/1', $browser->getCrawler()->filter('h1')->text());
        $stored = self::reader()->one(ObjectType::Contract, self::id($new), '*')->content;
        self::assertSame([$counterparty, 1200.5, null], [$stored['counterparty'], $stored['yearly_value'], $stored['termination']]);

        // WHEN
        $browser->clickLink('Change');
        $browser->submitForm('Save', ['object[status]' => 'terminated', 'object[termination][reason]' => 'replaced', 'object[termination][on]' => '2026-05-01']);

        // THEN
        self::assertStringContainsString('replaced, received on 2026-05-01', $browser->getCrawler()->filter('dl')->text());
        self::assertEquals(
            ['status' => 'terminated', 'termination' => ['reason' => 'replaced', 'on' => '2026-05-01']] + $stored,
            self::reader()->one(ObjectType::Contract, self::id($new), '*')->content,
        );
    }

    /** @param array<string, mixed> $typed */
    #[TestWith([['status' => 'active'], 'number'])]
    #[TestWith([['status' => 'draft', 'yearly_value' => 'much'], 'yearly_value'])]
    #[TestWith([['status' => 'draft', 'starts_on' => '2026-02-01', 'ends_on' => '2026-01-31'], 'ends_on'])]
    #[TestWith([['status' => 'terminated', 'number' => 'T/2'], 'termination/reason'])]
    #[TestWith([['status' => 'active', 'number' => 'T/2', 'termination' => ['reason' => 'replaced']], 'termination/reason'])]
    public function testWhatDependsOnTheStatusOfAContractIsChecked(array $typed, string $field): void
    {
        // GIVEN
        $browser = self::somebody();
        $new = $browser->request('GET', '/contracts/new?counterparty=' . self::counterparty());

        // WHEN
        $page = $browser->request('POST', self::action($new), ['revision' => '0', 'object' => $typed]);

        // THEN
        self::assertSame(422, $browser->getResponse()->getStatusCode());
        self::assertCount(1, $page->filter('.finding'));
        self::assertCount(1, $page->filter(\sprintf('[id="%s"] .finding', $field)));
    }

    public function testANumberIsGivenToOneContractOnly(): void
    {
        // GIVEN
        $browser = self::somebody();
        [$id, $content] = self::contract('ONE/1');
        $taken = new StoredObject($id, 1, $content, new Change(new \DateTimeImmutable(), 'test'));
        $new = $browser->request('GET', '/contracts/new?counterparty=' . self::counterparty());

        // WHEN
        $page = $browser->submitForm('Save', [
            'object[status]' => 'active', 'object[number]' => " ONE/1\u{A0}", 'object[unit]' => self::option($new, 'unit', 5),
            'object[category]' => self::option($new, 'category', 1), 'object[starts_on]' => '2026-01-01', 'object[subject]' => 'Typed',
        ]);

        // THEN
        self::assertSame(409, $browser->getResponse()->getStatusCode());
        self::assertSame("The contract with Anna O'Neil <b> has this number already.", $page->filter('#number .finding')->text());
        self::assertSame('/contracts/' . $id, $page->filter('.notice li a')->last()->attr('href'));
        self::assertSame('Typed', $page->filter('input[name="object[subject]"]')->attr('value'));

        // WHEN the contract itself is saved with its number
        $browser->request('GET', \sprintf('/contracts/%s/edit', $taken->id));
        $browser->submitForm('Save', ['object[subject]' => 'Agreed again']);

        // THEN
        self::assertStringContainsString('Agreed again', $browser->getCrawler()->filter('dl')->text());
    }

    #[TestWith(["12345678901234567890123456789012345678901", 'more than 40 characters'])]
    #[TestWith(["T/\0", 'NUL character'])]
    public function testANumberThatNoContractCanHaveIsSaidAtItsField(string $number, string $reason): void
    {
        // GIVEN
        $browser = self::somebody();
        $new = $browser->request('GET', '/contracts/new?counterparty=' . self::counterparty());
        $object = [
            'counterparty' => $new->filter('select[name="object[counterparty]"] option[selected]')->attr('value'), 'unit' => self::option($new, 'unit', 5),
            'category' => self::option($new, 'category', 1), 'status' => 'active', 'starts_on' => '2026-01-01', 'subject' => 'Typed', 'number' => $number,
        ];

        // WHEN
        $page = $browser->request('POST', self::action($new), ['revision' => '0', 'object' => $object]);

        // THEN
        self::assertSame(422, $browser->getResponse()->getStatusCode());
        self::assertStringContainsString($reason, $page->filter('#number .finding')->text());
        self::assertSame('Typed', $page->filter('input[name="object[subject]"]')->attr('value'));
    }

    public function testANameThatIsTooLongToSearchForIsSaidAtItsRow(): void
    {
        // GIVEN
        $browser = self::somebody();
        $browser->request('GET', '/counterparties/new');
        $begin = str_repeat('x', 256);

        // WHEN
        $page = $browser->submitForm('Save', self::PERSON + ['object[relations][0][find]' => $begin]);

        // THEN
        self::assertSame(422, $browser->getResponse()->getStatusCode());
        self::assertStringContainsString('cannot be searched for', $page->filter('[id="relations/0/other"] .finding')->text());
        self::assertSame($begin, $page->filter('input[name="object[relations][0][find]"]')->attr('value'));
        self::assertSame("O'Neil <b>", $page->filter('input[name="object[name]"]')->attr('value'));
    }

    public function testARowStaysWhereItIsWhileItsCounterpartyIsLookedFor(): void
    {
        // GIVEN
        [$first, $second, $id] = [self::counterparty(), self::counterparty(), self::counterparty()];
        self::store('PUT', '/objects/counterparty/' . $first, ['name' => 'Looked for'] + self::content($first));
        self::store('PUT', '/objects/counterparty/' . $id, ['relations' => [['kind' => 'owner', 'other' => $first], ['kind' => 'guarantor', 'other' => $second]]] + self::content($id));
        $browser = self::somebody();
        $browser->request('GET', \sprintf('/counterparties/%s/edit', $id));

        // WHEN
        $page = $browser->submitForm('Save', ['object[relations][0][kind]' => '', 'object[relations][0][other]' => '', 'object[relations][0][find]' => 'lóOKed']);

        // THEN
        self::assertStringContainsString('Choose one', $page->filter('[id="relations/0/other"] .finding')->text());
        self::assertCount(2, $page->filter('[id="relations/0/other"] option'));
        self::assertCount(0, $page->filter('[id="relations/1/other"] .finding'));
        self::assertSame($second, $page->filter('[id="relations/1/other"] option[selected]')->attr('value'));

        // WHEN
        $browser->submitForm('Save', ['object[relations][0][kind]' => 'subsidiary', 'object[relations][0][other]' => $first]);

        // THEN
        self::assertEquals([['kind' => 'subsidiary', 'other' => $first], ['kind' => 'guarantor', 'other' => $second]], self::content($id)['relations']);
    }

    public function testOfTwoWhoChangeTheSameCounterpartyTheSecondIsTold(): void
    {
        // GIVEN
        $id = self::counterparty();
        [$first, $second] = [self::somebody(1), self::somebody(2)];

        foreach ([$first, $second] as $browser) {
            $browser->request('GET', \sprintf('/counterparties/%s/edit', $id));
        }

        $first->submitForm('Save', ['object[email]' => 'first@example.com', 'object[known_since]' => '2026-03-03', 'object[tags][0]' => 'of the first']);

        // WHEN
        $page = $second->submitForm('Save', ['object[email]' => 'second@example.com', 'object[name]' => 'Second']);

        // THEN
        self::assertSame(409, $second->getResponse()->getStatusCode());
        self::assertStringContainsString($first->getCookieJar()->get('employee_name')?->getValue() ?? '', $page->filter('.notice')->text());
        self::assertSame(['Email', 'Known since', 'Tags'], $page->filter('.notice tbody tr')->each(static fn(Crawler $row): string => $row->filter('td')->first()->text()));
        self::assertStringEndsWith('first@example.com yours: second@example.com', $page->filter('.notice tbody tr')->first()->text());
        self::assertSame(2, self::reader()->one(ObjectType::Counterparty, $id, '*')->revision);

        // WHEN
        $second->submitForm('Save');

        // THEN
        $content = self::content($id);
        self::assertSame(['second@example.com', 'Second', '2026-03-03', ['of the first']], [$content['email'], $content['name'], $content['known_since'], $content['tags']]);
    }

    public function testWhatWasTypedStaysWhenTheCounterpartyIsDeletedMeanwhile(): void
    {
        // GIVEN
        $id = self::counterparty();
        $browser = self::somebody();
        $browser->request('GET', \sprintf('/counterparties/%s/edit', $id));
        self::store('DELETE', '/objects/counterparty/' . $id);

        // WHEN
        $page = $browser->submitForm('Save', ['object[email]' => 'typed@example.com']);

        // THEN
        self::assertSame(410, $browser->getResponse()->getStatusCode());
        self::assertStringContainsString('deleted it', $page->filter('.notice')->text());
        self::assertSame('typed@example.com', $page->filter('input[name="object[email]"]')->attr('value'));

        // WHEN it is restored, and the form is saved after all
        self::store('POST', \sprintf('/objects/counterparty/%s/revisions/1/restore', $id));
        $browser->submitForm('Save');
        $browser->submitForm('Save');

        // THEN
        self::assertSame('typed@example.com', self::content($id)['email']);
    }

    public function testAFormIsSavedOnceWhenTheTokenEndsWhileItIsOpen(): void
    {
        // GIVEN
        [$id] = self::contract('TOKEN/1');
        $browser = self::somebody();
        $browser->request('GET', \sprintf('/contracts/%s/edit', $id));
        self::withdrawTokens();
        $browser->followRedirects(false);

        // WHEN
        $browser->submitForm('Save', ['object[number]' => 'TOKEN/2']);

        // THEN
        self::assertSame(303, $browser->getResponse()->getStatusCode());
        $saved = self::reader()->one(ObjectType::Contract, $id, 'number');
        self::assertSame([2, 'TOKEN/2'], [$saved->revision, $saved->text('number')]);
    }

    public function testAFormThatIsRefusedComesBackWhenTheTokenEndsWhileItIsOpen(): void
    {
        // GIVEN
        $id = self::counterparty();
        $browser = self::somebody();
        $browser->request('GET', \sprintf('/counterparties/%s/edit', $id));
        self::store('PUT', '/objects/counterparty/' . $id, ['email' => 'second@example.com'] + self::content($id));
        self::withdrawTokens();

        // WHEN
        $page = $browser->submitForm('Save', ['object[name]' => 'Typed']);

        // THEN
        self::assertSame(409, $browser->getResponse()->getStatusCode());
        self::assertSame('Typed', $page->filter('input[name="object[name]"]')->attr('value'));
        self::assertSame(2, self::reader()->one(ObjectType::Counterparty, $id, 'name')->revision);
    }

    public function testAnEarlierRevisionIsLookedAtAndRestored(): void
    {
        // GIVEN
        $id = self::counterparty();
        $browser = self::somebody();
        $before = self::content($id);
        $browser->request('GET', \sprintf('/counterparties/%s/edit', $id));
        $browser->submitForm('Save', ['object[name]' => 'Changed', 'object[tags][0]' => 'changed']);

        // WHEN
        $history = $browser->clickLink('History');

        // THEN
        $rows = $history->filter('tbody tr')->each(static fn(Crawler $row): string => $row->filter('td')->each(static fn(Crawler $cell): string => $cell->text())[3]);
        self::assertSame(['update', 'create'], $rows);
        self::assertStringContainsString((string) $browser->getCookieJar()->get('employee_name')?->getValue(), $history->filter('tbody tr')->first()->text());
        self::assertStringEndsWith('name, tags', $history->filter('tbody tr')->first()->text());

        // WHEN
        $revision = $browser->clickLink('1');

        // THEN
        self::assertSame(['Name', 'Tags'], $revision->filter('.differs')->each(static fn(Crawler $row): string => $row->filter('td')->first()->text()));

        // WHEN
        $browser->submitForm('Restore this revision');

        // THEN
        self::assertSame($before, self::content($id));
        self::assertStringContainsString('restore of revision 1', $browser->clickLink('History')->filter('tbody tr')->first()->text());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testARevisionWhoseNumberHasBeenGivenAwayIsNotRestored(bool $deletedBefore): void
    {
        // GIVEN
        $browser = self::somebody();
        $number = $deletedBefore ? 'REV/1' : 'REV/2';
        [$id, $content] = self::contract($number);

        if ($deletedBefore) {
            self::store('DELETE', '/objects/contract/' . $id);
        } else {
            self::store('PUT', '/objects/contract/' . $id, ['number' => 'REV/3'] + $content);
        }

        self::contract($number);
        $browser->request('GET', \sprintf('/contracts/%s/history/1', $id));

        // WHEN
        $page = $browser->submitForm($deletedBefore ? 'Restore this revision alone' : 'Restore this revision');

        // THEN
        self::assertSame(409, $browser->getResponse()->getStatusCode());
        self::assertStringContainsString("Number: The contract with Anna O'Neil <b> has this number already.", $page->filter('.notice')->text());
        self::assertCount(1, self::reader()->page(ObjectType::Contract, 'number', new Filter()->equal('number', $number))->objects);
    }

    public function testADeletedContractIsBroughtBack(): void
    {
        // GIVEN
        $browser = self::somebody();
        [$id, $content] = self::contract('DEL/1');
        $browser->request('GET', \sprintf('/contracts/%s/delete', $id));

        // WHEN
        $browser->submitForm('Delete it');

        // THEN
        self::assertSame(410, self::store('GET', '/objects/contract/' . $id)->getStatusCode());

        // WHEN
        $browser->clickLink('1');
        $browser->submitForm('Restore this revision alone');

        // THEN
        self::assertSame('Contract DEL/1', $browser->getCrawler()->filter('h1')->text());
        self::assertSame($content, self::reader()->one(ObjectType::Contract, $id, '*')->content);
    }

    public function testADashInANameIsShownAsItIs(): void
    {
        // GIVEN
        $browser = self::somebody();
        $id = self::counterparty();
        $before = self::content($id);
        self::store('PUT', '/objects/counterparty/' . $id, ['name' => 'Office – 2nd floor'] + $before);
        self::store('PUT', '/objects/counterparty/' . $id, ['name' => 'Office 2nd floor', 'unit' => self::reader()->page(ObjectType::Unit, 'name', new Filter()->equal('name', 'Team 7'))->objects[0]->id] + $before);

        // WHEN
        $rows = $browser->request('GET', \sprintf('/counterparties/%s/history/2', $id))->filter('.differs')->each(static fn(Crawler $row): string => $row->text());

        // THEN
        self::assertSame(['Name Office – 2nd floor Office 2nd floor', 'Unit The organisation Team 7'], $rows);
    }

    public function testTheHistoryGoesOnBehindItsFirstPage(): void
    {
        // GIVEN
        $id = self::counterparty();

        foreach (range(1, 24) as $number) {
            self::store('PUT', '/objects/counterparty/' . $id, ['email' => $number . '@example.com'] + self::content($id));
        }

        $browser = self::somebody();
        $first = $browser->request('GET', \sprintf('/counterparties/%s/history', $id));

        // WHEN
        $second = $browser->clickLink('Older ones');

        // THEN
        $rows = static fn(Crawler $page): array => $page->filter('tbody tr')->each(static fn(Crawler $row): string => $row->filter('td')->eq(0)->text() . ' ' . $row->filter('td')->eq(3)->text());
        self::assertSame([...array_map(static fn(int $number): string => $number . ' update', range(25, 2)), '1 create'], [...$rows($first), ...$rows($second)]);
    }

    public function testARestorationThatWasDecidedOnSomethingElseIsRefused(): void
    {
        // GIVEN
        $id = self::counterparty();
        $browser = self::somebody();
        $before = self::content($id);
        self::store('PUT', '/objects/counterparty/' . $id, ['email' => 'second@example.com'] + $before);
        $browser->request('GET', \sprintf('/counterparties/%s/history/1', $id));
        self::store('PUT', '/objects/counterparty/' . $id, ['email' => 'third@example.com'] + $before);

        // WHEN
        $page = $browser->submitForm('Restore this revision');

        // THEN
        self::assertSame(409, $browser->getResponse()->getStatusCode());
        self::assertStringContainsString('Somebody changed it', $page->filter('.notice')->text());
        self::assertStringContainsString('third@example.com', $page->filter('table')->text());
        self::assertSame('third@example.com', self::content($id)['email']);
    }

    public function testSomebodyWhoIsGoneIsNamedNeitherByARestorationNorByAForm(): void
    {
        // GIVEN
        $browser = self::somebody();
        $gone = self::counterparty();
        $id = self::counterparty();
        self::store('PUT', '/objects/counterparty/' . $id, ['relations' => [['kind' => 'owner', 'other' => $gone]]] + self::content($id));
        self::store('DELETE', '/objects/counterparty/' . $gone);
        $browser->request('GET', \sprintf('/counterparties/%s/history/2', $id));

        // WHEN
        $page = $browser->submitForm('Restore this revision');

        // THEN
        self::assertSame(409, $browser->getResponse()->getStatusCode());
        self::assertStringContainsString('Relations 1 other: There is no object', $page->filter('.notice')->text());

        // WHEN the counterparty that lost the reference is changed
        self::assertSame([['kind' => 'owner']], self::content($id)['relations']);
        $browser->request('GET', \sprintf('/counterparties/%s/edit', $id));
        $browser->submitForm('Save', ['object[email]' => 'new@example.com']);

        // THEN
        self::assertSame([], self::content($id)['relations']);
    }

    public function testACounterpartyWithContractsIsKept(): void
    {
        // GIVEN
        $browser = self::somebody();
        $contract = self::activeContract();
        $path = \sprintf('/counterparties/%s/delete', $contract->text('counterparty'));

        // WHEN
        $question = $browser->request('GET', $path);

        // THEN
        self::assertStringContainsString('Contract ' . $contract->text('number'), $question->filter('main')->text());
        self::assertCount(0, $question->selectButton('Delete it'));

        // WHEN it is sent all the same
        $answer = $browser->request('POST', $path, ['revision' => '1']);

        // THEN
        self::assertSame(409, $browser->getResponse()->getStatusCode());
        self::assertStringContainsString('Contract ' . $contract->text('number'), $answer->filter('main')->text());
        self::assertSame(200, self::store('GET', '/objects/counterparty/' . $contract->text('counterparty'))->getStatusCode());
    }

    public function testADeletedCounterpartyComesBackWithWhatWasDeletedAlong(): void
    {
        // GIVEN
        $browser = self::somebody();
        $id = self::counterparty();
        $address = self::address($id);
        $related = self::counterparty();
        self::store('PUT', '/objects/counterparty/' . $related, ['relations' => [['kind' => 'owner', 'other' => $id]]] + self::content($related));

        // WHEN
        $question = $browser->request('GET', \sprintf('/counterparties/%s/delete', $id));

        // THEN
        self::assertStringContainsString('home: Lipowa 1, Lublin', $question->filter('main')->text());

        // WHEN
        $history = $browser->submitForm('Delete it');

        // THEN
        self::assertStringContainsString('It is deleted', $history->filter('.notice')->text());
        self::assertSame([410, 410], [self::store('GET', '/objects/counterparty/' . $id)->getStatusCode(), self::store('GET', $address)->getStatusCode()]);

        // WHEN
        $browser->clickLink('1');
        $browser->submitForm('Restore it with all that was deleted along');

        // THEN
        self::assertStringContainsString('Lipowa 1, Lublin', $browser->getCrawler()->filter('main')->text());
        self::assertSame(200, self::store('GET', $address)->getStatusCode());
        self::assertEquals([['kind' => 'owner', 'other' => $id]], self::content($related)['relations']);
    }

    public function testWhatDoesNotComeBackIsShownAndCanFollow(): void
    {
        // GIVEN
        $browser = self::somebody();
        $id = self::counterparty();
        [$address, $erased] = [self::address($id), self::address($id)];
        $related = self::counterparty();
        self::store('PUT', '/objects/counterparty/' . $related, ['relations' => [['kind' => 'owner', 'other' => $id]]] + self::content($related));
        self::store('DELETE', '/objects/counterparty/' . $id);
        self::store('DELETE', $erased . '?erase=true');
        self::store('PUT', '/objects/counterparty/' . $related, ['name' => 'Renamed'] + self::content($related));
        $browser->request('GET', \sprintf('/counterparties/%s/history/1', $id));

        // WHEN
        $page = $browser->submitForm('Restore this revision alone');

        // THEN
        self::assertSame("Anna O'Neil <b> is restored", $page->filter('h1')->text());
        self::assertEqualsCanonicalizing([
            'Counterparty address, 1: were deleted along with it, and are still deleted.',
            'Counterparty address, 1: were erased since.',
            'Counterparty, 1: were changed since, and are left as they are. Anna Renamed',
        ], $page->filter('.notice li')->each(static fn(Crawler $one): string => $one->text()));

        // WHEN
        $page = $browser->submitForm('Bring back what can come back');

        // THEN
        self::assertSame([200, 410], [self::store('GET', $address)->getStatusCode(), self::store('GET', $erased)->getStatusCode()]);
        self::assertCount(2, $page->filter('.notice li'));
        self::assertCount(0, $page->filter('main form'));
    }

    public function testADeletionThatWasDecidedOnSomethingElseIsRefused(): void
    {
        // GIVEN
        $browser = self::somebody();
        $id = self::counterparty();
        $browser->request('GET', \sprintf('/counterparties/%s/delete', $id));
        self::store('PUT', '/objects/counterparty/' . $id, ['email' => 'second@example.com'] + self::content($id));

        // WHEN
        $page = $browser->submitForm('Delete it');

        // THEN
        self::assertSame(409, $browser->getResponse()->getStatusCode());
        self::assertStringContainsString('Somebody changed it', $page->filter('.notice')->text());
        self::assertSame(200, self::store('GET', '/objects/counterparty/' . $id)->getStatusCode());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testNothingIsLeftOfAnErasedCounterparty(bool $deletedBefore): void
    {
        // GIVEN
        $browser = self::somebody();
        $id = self::counterparty();

        if ($deletedBefore) {
            self::store('DELETE', '/objects/counterparty/' . $id);
        }

        // WHEN
        $question = $browser->request('GET', \sprintf('/counterparties/%s/erase', $id));

        // THEN
        self::assertStringContainsString('cannot be undone', $question->filter('.notice')->text());

        // WHEN
        $history = $browser->submitForm('Erase it for good');

        // THEN
        self::assertStringContainsString('It is erased', $history->filter('.notice')->text());
        self::assertStringNotContainsString("O'Neil", (string) $browser->getResponse()->getContent());
        self::assertSame($deletedBefore ? ['erase', 'delete', 'create'] : ['erase', 'create'], $history->filter('tbody tr')->each(static fn(Crawler $row): string => $row->filter('td')->eq(3)->text()));
        self::assertCount(0, $history->filter('tbody a'));
        self::assertNull(self::reader()->revision(ObjectType::Counterparty, $id, 1)->content);
        self::assertStringContainsString('no content', $browser->request('GET', \sprintf('/counterparties/%s/history/1', $id))->filter('.notice')->text());
    }

    /** Every token that was issued ends with its profile. */
    private static function withdrawTokens(): void
    {
        $old = self::$access->token();
        self::assertSame(204, self::store('DELETE', '/profiles/' . ReadingProfile::Everything->value)->getStatusCode());
        $profile = json_decode((string) file_get_contents(\dirname(__DIR__) . '/definitions/profiles/' . ReadingProfile::Everything->value . '.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($profile);
        /** @var array<string, mixed> $profile */
        self::assertSame(201, self::store('PUT', '/profiles/' . ReadingProfile::Everything->value, $profile)->getStatusCode());
        self::assertSame(401, self::store('GET', '/types')->getStatusCode());
        self::assertNotSame($old, self::$access->newToken());
    }

    private static function browser(): HttpKernelBrowser
    {
        $browser = new HttpKernelBrowser(new Kernel('test', true), ['HTTP_ORIGIN' => 'http://localhost']);
        $browser->followRedirects();

        return $browser;
    }

    /** @param int $number another one is another employee */
    private static function somebody(int $number = 1): HttpKernelBrowser
    {
        $browser = self::browser();
        $employee = $browser->request('GET', '/employee')->filter('select[name=employee] option')->eq($number)->attr('value');
        $browser->submitForm('That is me', ['employee' => $employee]);
        self::assertInstanceOf(Cookie::class, $browser->getCookieJar()->get('employee'));

        return $browser;
    }

    /** @return string the id of a new one, without contracts */
    private static function counterparty(): string
    {
        $id = ObjectId::new()->value;
        $unit = self::reader()->page(ObjectType::Unit, 'name', limit: 1)->objects[0]->id;
        self::assertSame(201, self::store('PUT', '/objects/counterparty/' . $id, ['kind' => 'person', 'name' => "O'Neil <b>", 'first_name' => 'Anna', 'unit' => $unit])->getStatusCode());

        return $id;
    }

    /** @return array{string, array<string, mixed>} the id of a new one and what the store holds of it */
    private static function contract(string $number): array
    {
        $id = ObjectId::new()->value;
        $content = [
            'number' => $number, 'counterparty' => self::counterparty(), 'unit' => self::reader()->page(ObjectType::Unit, 'name', limit: 1)->objects[0]->id,
            'category' => self::reader()->page(ObjectType::ContractCategory, 'name', limit: 1)->objects[0]->id, 'status' => 'active', 'starts_on' => '2026-01-01', 'yearly_value' => 1200.5,
        ];
        self::assertSame(201, self::store('PUT', '/objects/contract/' . $id, $content)->getStatusCode());

        return [$id, self::reader()->one(ObjectType::Contract, $id, '*')->content];
    }

    /** @return string the path of a new one in the store */
    private static function address(string $counterparty): string
    {
        $path = '/objects/counterparty_address/' . ObjectId::new()->value;
        self::assertSame(201, self::store('PUT', $path, ['counterparty' => $counterparty, 'kind' => 'home', 'street' => 'Lipowa 1', 'city' => 'Lublin'])->getStatusCode());

        return $path;
    }

    private static function option(Crawler $page, string $field, int $number): string
    {
        return (string) $page->filter(\sprintf('select[name="object[%s]"] option', $field))->eq($number)->attr('value');
    }

    private static function action(Crawler $form): string
    {
        return (string) $form->filter('form.edit')->attr('action');
    }

    /** @return string the id of what the form is about */
    private static function id(Crawler $form): string
    {
        return explode('/', self::action($form))[2];
    }

    private static function activeContract(): StoredObject
    {
        return self::reader()->page(ObjectType::Contract, 'number,counterparty', new Filter()->equal('status', 'active'), limit: 1)->objects[0];
    }

    private static function reader(): StoreReader
    {
        return new StoreReader(new RetryableHttpClient(HttpClient::createForBaseUri(RunningStore::URL)), self::$access);
    }

    /** @return array<string, mixed> */
    private static function content(string $counterparty): array
    {
        return self::reader()->one(ObjectType::Counterparty, $counterparty, '*')->content;
    }

    /** @param array<string, mixed>|null $content */
    private static function store(string $method, string $path, ?array $content = null): ResponseInterface
    {
        $response = HttpClient::create()->request($method, RunningStore::URL . $path, [
            'headers' => ['Content-Type' => 'application/json', 'Caller-Identity' => 'test'] + ($method === 'GET' ? ['Authorization' => 'Bearer ' . self::$access->token()] : []),
            'body' => $content === null ? '' : json_encode($content, \JSON_THROW_ON_ERROR),
        ]);
        self::assertLessThan(500, $response->getStatusCode());

        return $response;
    }
}
