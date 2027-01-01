<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Objects;

use App\Tests\UserInterface\Http\ApiTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class ReadObjectsTest extends ApiTestCase
{
    private const string FIRST = '/objects/order/0195c1a2-7b3e-7f10-9c44-000000000001';

    private const string SECOND = '/objects/order/0195c1a2-7b3e-7f10-9c44-000000000002';

    protected function setUp(): void
    {
        parent::setUp();
        $this->send('POST', '/types', <<<'JSON'
            {"name": "order", "description": "An order.", "fields": [
                {"name": "total", "kind": "decimal", "precision": 15, "scale": 2, "classification": "public", "description": "A total.", "filterable": true},
                {"name": "paid", "kind": "datetime", "classification": "public", "description": "A moment."},
                {"name": "note", "kind": "text", "classification": "public", "description": "A note."}
            ]}
            JSON);
        $this->send('PUT', self::FIRST, '{"total": 9999999999999.99, "paid": "2026-12-31T23:59:59+02:00"}', caller: 'anna');
        $this->send('PUT', self::SECOND, '{"total": 1.5, "note": "żółć"}', caller: 'jan');
    }

    public function testAnObjectIsAnsweredAsItWasWritten(): void
    {
        // WHEN
        $response = $this->send('GET', self::FIRST);
        $object = self::json($response);

        // THEN
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['id', 'revision', 'created', 'changed', 'content'], array_keys($object));
        self::assertSame(['0195c1a2-7b3e-7f10-9c44-000000000001', 1], [$object['id'], $object['revision']]);
        self::assertSame(['total' => 9999999999999.99, 'paid' => '2026-12-31T21:59:59Z', 'note' => null], $object['content']);
        self::assertSame($object['created'], $object['changed']);
        self::assertIsArray($object['created']);
        self::assertSame('anna', $object['created']['by']);
        self::assertIsString($object['created']['at']);
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $object['created']['at']);
    }

    public function testAListIsSearchedByAPartOfATextAsSoonAsItIsSwitchedOn(): void
    {
        // GIVEN
        $path = '/objects/order?filter=' . rawurlencode("note contains 'ZOL'");
        $type = (array) self::json($this->send('GET', '/types/order'))['definition'];
        self::assertIsArray($type['fields']);
        $refused = $this->send('GET', $path);

        // WHEN
        $type['fields'][2] = ['name' => 'note', 'kind' => 'text', 'max_length' => 255, 'searchable' => true, 'classification' => 'public', 'description' => 'A note.'];
        $changed = $this->send('POST', '/types', json_encode(['name' => 'letter'] + $type, \JSON_THROW_ON_ERROR));
        $this->send('PUT', '/objects/letter/0195c1a2-7b3e-7f10-9c44-000000000003', '{"note": "Żółć"}', caller: 'jan');
        $found = $this->send('GET', str_replace('order', 'letter', $path));

        // THEN
        self::assertSame([400, 201, 200], [$refused->getStatusCode(), $changed->getStatusCode(), $found->getStatusCode()]);
        self::assertStringContainsString('query.not_searchable', (string) $refused->getContent());
        self::assertStringContainsString('"note":"Żółć"', (string) $found->getContent());
    }

    public function testTheContentCanBeSentBack(): void
    {
        // GIVEN
        $content = self::json($this->send('GET', self::FIRST))['content'];

        // WHEN
        $this->send('PUT', self::FIRST, json_encode($content, \JSON_THROW_ON_ERROR), caller: 'jan');

        // THEN
        self::assertSame(1, self::json($this->send('GET', self::FIRST))['revision']);
    }

    #[DataProvider('longTexts')]
    public function testALongTextCanBeSentBackAsItCame(string $text): void
    {
        // GIVEN
        $this->send('PUT', self::FIRST, json_encode(['note' => $text], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_LINE_TERMINATORS), caller: 'anna');
        $revision = '"revision":2,';
        $answer = (string) $this->send('GET', self::FIRST)->getContent();
        self::assertStringContainsString($revision, $answer);
        $content = substr($answer, (int) strpos($answer, '"content":') + 10, -1);

        // WHEN
        $response = $this->send('PUT', self::FIRST, $content, caller: 'anna');

        // THEN
        self::assertSame(204, $response->getStatusCode());
        self::assertStringContainsString($revision, (string) $this->send('GET', self::FIRST)->getContent());
        self::assertStringContainsString($content, (string) $this->send('GET', '/objects/order')->getContent());
    }

    /** @return iterable<string, array{string}> */
    public static function longTexts(): iterable
    {
        yield 'letters outside ASCII' => [str_repeat('ż', 800_000)];
        yield 'markup' => [str_repeat('<', 900_000)];
        yield 'separators of lines' => [str_repeat("\u{2028}", 800_000)];
    }

    public function testAListIsReadPageByPage(): void
    {
        // WHEN
        $first = self::json($this->send('GET', '/objects/order?sort=-total&limit=1&select=note'));
        self::assertIsString($first['next']);
        $second = self::json($this->send('GET', '/objects/order?sort=-total&limit=1&select=note&cursor=' . $first['next']));

        // THEN
        self::assertSame([['note' => null]], self::contents($first));
        self::assertSame([['note' => 'żółć']], self::contents($second));
        self::assertNull($second['next']);
        self::assertCount(2, self::contents(self::json($this->send('GET', '/objects/order'))));
    }

    public function testAStructureIsWrittenReadAndFiltered(): void
    {
        // GIVEN
        $this->send('POST', '/types', <<<'JSON'
            {"name": "customer", "description": "A customer.", "versioned": true, "fields": [
                {"name": "address", "kind": "structure", "classification": "pii", "description": "An address.", "fields": [
                    {"name": "city", "kind": "text", "max_length": 50, "classification": "pii", "description": "A city.", "filterable": true},
                    {"name": "street", "kind": "text", "classification": "pii", "description": "A street."}
                ]}
            ]}
            JSON);
        $uri = '/objects/customer/0195c1a2-7b3e-7f10-9c44-000000000001';
        $address = ['address' => ['city' => 'Lublin', 'street' => null]];

        // WHEN
        $this->send('PUT', $uri, '{"address": {"city": "Lublin"}}', caller: 'anna');
        $this->send('PUT', $uri, json_encode(self::json($this->send('GET', $uri))['content'], \JSON_THROW_ON_ERROR), caller: 'anna');

        // THEN
        self::assertSame([1, $address], array_values(array_intersect_key(self::json($this->send('GET', $uri)), ['revision' => 1, 'content' => 1])));
        self::assertSame($address, self::json($this->send('GET', $uri . '/revisions/1'))['content']);
        self::assertSame([$address], self::contents(self::json($this->send('GET', '/objects/customer?sort=address.city&filter=' . rawurlencode("address.city == 'Lublin'")))));
        self::assertProblem(422, [['pointer' => '/address/city', 'code' => 'mapping.type']], $this->send('PUT', $uri, '{"address": {"city": 1}}', caller: 'anna'));

        // WHEN
        $this->send('PUT', $uri, '{}', caller: 'anna');

        // THEN
        self::assertSame(['address' => null], self::json($this->send('GET', $uri))['content']);
    }

    public function testAListOfAnObjectIsWrittenAndRead(): void
    {
        // GIVEN
        $this->send('POST', '/types', <<<'JSON'
            {"name": "customer", "description": "A customer.", "versioned": true, "fields": [
                {"name": "phones", "kind": "list", "max_items": 2, "classification": "pii", "description": "Phones.", "of": {"kind": "structure", "fields": [
                    {"name": "number", "kind": "text", "required": true, "classification": "pii", "description": "A number."},
                    {"name": "note", "kind": "text", "classification": "pii", "description": "When to call."}
                ]}},
                {"name": "tags", "kind": "list", "classification": "public", "description": "Tags.", "of": {"kind": "text"}}
            ]}
            JSON);
        $uri = '/objects/customer/0195c1a2-7b3e-7f10-9c44-000000000001';
        $content = ['phones' => [['number' => '2'], ['number' => '1', 'note' => 'late']], 'tags' => []];

        // WHEN
        $this->send('PUT', $uri, '{"phones": [{"number": "2"}, {"number": "1", "note": "late"}]}', caller: 'anna');
        $this->send('PUT', $uri, json_encode(self::json($this->send('GET', $uri))['content'], \JSON_THROW_ON_ERROR), caller: 'anna');

        // THEN
        self::assertSame([1, $content], array_values(array_intersect_key(self::json($this->send('GET', $uri)), ['revision' => 1, 'content' => 1])));
        self::assertSame($content, self::json($this->send('GET', $uri . '/revisions/1'))['content']);
        self::assertSame([['tags' => []]], self::contents(self::json($this->send('GET', '/objects/customer?select=tags'))));
        self::assertProblem(422, [['pointer' => '/phones/1/number', 'code' => 'object.required'], ['pointer' => '/tags/0', 'code' => 'object.empty_entry']], $this->send('PUT', $uri, '{"phones": [{"number": "1"}, {"note": "a"}], "tags": [null]}', caller: 'anna'));
        self::assertStringContainsString('"of":{"kind":"text"}', (string) $this->send('GET', '/types/customer')->getContent());
    }

    public function testAListIsFiltered(): void
    {
        // WHEN
        $page = self::json($this->send('GET', '/objects/order?select=note&filter=' . rawurlencode('total >= 1.5 and not (total > 2)')));

        // THEN
        self::assertSame([['note' => 'żółć']], self::contents($page));
    }

    /** @param list<array<string, string>> $errors */
    #[DataProvider('refused')]
    public function testARefusalNamesTheParameter(string $uri, int $status, array $errors): void
    {
        self::assertProblem($status, $errors, $this->send('GET', $uri));
    }

    /** @return iterable<string, array{string, int, list<array<string, string>>}> */
    public static function refused(): iterable
    {
        yield 'no page at all' => ['/objects/order?limit=0', 400, [['parameter' => 'limit', 'code' => 'query.not_valid']]];
        yield 'too long a page' => ['/objects/order?limit=101', 400, [['parameter' => 'limit', 'code' => 'query.not_valid']]];
        yield 'a parameter that is not there' => ['/objects/order?where=1', 400, [['parameter' => 'where', 'code' => 'query.unknown_parameter']]];
        yield 'a list for a parameter' => ['/objects/order?sort[]=id', 400, [['parameter' => 'sort', 'code' => 'query.not_valid']]];
        yield 'a wrong field and a wrong order' => ['/objects/order?select=x&sort=note', 400, [
            ['parameter' => 'select', 'code' => 'query.unknown_field'],
            ['parameter' => 'sort', 'code' => 'query.not_sortable'],
        ]];
        yield 'a filter that is no expression' => ['/objects/order?filter=total%20%3D', 400, [['parameter' => 'filter', 'code' => 'query.not_valid']]];
        yield 'bytes that are no text in a filter' => ['/objects/order?filter=%FF%20%3D%3D%201%20or%20total%20%3D%3D%20%22%FF%22', 400, [
            ['parameter' => 'filter', 'code' => 'query.unknown_field'],
            ['parameter' => 'filter', 'code' => 'query.not_valid'],
        ]];
        yield 'bytes that are no text' => ['/objects/order?select=%FF%00&cursor=%FF', 400, [
            ['parameter' => 'select', 'code' => 'query.unknown_field'],
            ['parameter' => 'cursor', 'code' => 'query.not_valid'],
        ]];
        yield 'a wrong id' => ['/objects/order/1', 400, [['parameter' => 'id', 'code' => 'path.not_valid']]];
        yield 'an object that is not there' => ['/objects/order/0195c1a2-7b3e-7f10-9c44-000000000003', 404, []];
        yield 'a type that is not there' => ['/objects/customer', 404, []];
        yield 'an object of a type that is not there' => ['/objects/order_v1/0195c1a2-7b3e-7f10-9c44-000000000001', 404, []];
    }

    /**
     * @param array<mixed> $page
     *
     * @return list<mixed>
     */
    private static function contents(array $page): array
    {
        self::assertIsArray($page['objects']);

        return array_map(static fn(mixed $object): mixed => ((array) $object)['content'] ?? null, array_values($page['objects']));
    }
}
