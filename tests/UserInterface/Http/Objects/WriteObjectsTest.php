<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Objects;

use App\Tests\UserInterface\Http\ApiTestCase;
use App\UserInterface\Http\Objects\WriteObjectsRequestResolver;
use Symfony\Component\HttpFoundation\Response;

final class WriteObjectsTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $field = static fn(string $more): string => \sprintf('{"classification": "public", "description": "A field.", %s}', $more);
        $unit = $field('"name": "title", "kind": "text", "max_length": 20');
        $contract = $field('"name": "number", "kind": "integer", "required": true') . ', ' . $field('"name": "unit", "kind": "reference", "to": "unit"');

        foreach (['unit' => $unit, 'contract' => $contract] as $name => $fields) {
            self::assertSame(201, $this->send('POST', '/types', \sprintf('{"name": "%s", "description": "A type.", "fields": [%s]}', $name, $fields))->getStatusCode());
        }
    }

    public function testEachObjectIsAnsweredInTheOrderSent(): void
    {
        // WHEN
        $first = $this->together(self::put('contract', 1, \sprintf('{"number": 1, "unit": "%s"}', self::id(1))), self::put('unit', 1, '{}'));
        $second = $this->together(self::delete('contract', 1), self::put('unit', 1, '{"title": "b"}', ', "expected_revision": 1'));

        // THEN
        self::assertSame(200, $first->getStatusCode());
        self::assertSame(\sprintf('{"writes":[{"type":"contract","id":"%s","revision":1},{"type":"unit","id":"%1$s","revision":1}]}', self::id(1)), $first->getContent());
        self::assertSame(\sprintf('{"writes":[{"type":"contract","id":"%s","revision":2},{"type":"unit","id":"%1$s","revision":2}]}', self::id(1)), $second->getContent());
        self::assertSame('anna', ((array) ($this->object('unit', 1)['changed'] ?? []))['by'] ?? null);
    }

    public function testEverythingWrongIsInTheAnswerAndNothingIsWritten(): void
    {
        // WHEN
        $refused = $this->together(self::put('unit', 1, '{}'), self::put('contract', 1, '{"number": "a", "other": 1}'), self::delete('unit', 2), self::put('ghost', 1, '{}'));

        // THEN
        self::assertProblem(422, [
            ['pointer' => '/writes/3/put/type', 'code' => 'object.no_such_type'],
            ['pointer' => '/writes/1/put/content/number', 'code' => 'mapping.type'],
            ['pointer' => '/writes/1/put/content/other', 'code' => 'object.unknown_field'],
            ['pointer' => '/writes/2/delete/id', 'code' => 'object.not_found'],
        ], $refused);
        self::assertSame(404, $this->send('GET', '/objects/unit/' . self::id(1))->getStatusCode());
    }

    public function testWhatIsStoredIsInTheWay(): void
    {
        // GIVEN
        $this->together(self::put('unit', 1, '{}'), self::put('contract', 1, \sprintf('{"number": 1, "unit": "%s"}', self::id(1))));

        // THEN
        self::assertProblem(409, [['pointer' => '/writes/0/delete/id', 'type' => 'contract', 'field' => 'unit', 'ids' => [self::id(1)], 'code' => 'object.referenced']], $this->together(self::delete('unit', 1)));
        self::assertProblem(409, [['pointer' => '/writes/0/put/expected_revision', 'code' => 'object.unexpected_revision']], $this->together(self::put('unit', 1, '{"title": "b"}', ', "expected_revision": 4')));
    }

    public function testAValueThatIsTakenIsNamedWithTheObjectThatHasIt(): void
    {
        // GIVEN
        $field = '{"classification": "public", "description": "A field.", "name": "number", "kind": "integer", "filterable": true}';
        self::assertSame(201, $this->send('POST', '/types', \sprintf('{"name": "label", "description": "A type.", "fields": [%s], "unique": [["number"]]}', $field))->getStatusCode());
        $this->together(self::put('label', 1, '{"number": 1}'));

        // THEN
        self::assertProblem(409, [['pointer' => '/writes/1/put/content/number', 'ids' => [self::id(1)], 'code' => 'object.value_taken']], $this->together(self::put('label', 2, '{"number": 2}'), self::put('label', 3, '{"number": 1}')));
        self::assertProblem(422, [['pointer' => '/writes/1/put/content/number', 'ids' => [self::id(2)], 'code' => 'object.value_taken']], $this->together(self::put('label', 2, '{"number": 2}'), self::put('label', 3, '{"number": 2}')));
    }

    public function testARequestThatCannotBeReadIsRefused(): void
    {
        self::assertProblem(400, [['pointer' => '', 'code' => 'source.malformed_json']], $this->send('POST', '/writes', '{', caller: 'anna'));
        self::assertProblem(422, [['pointer' => '/writes', 'code' => 'schema.minItems']], $this->together());
        self::assertProblem(415, [], $this->send('POST', '/writes', '{}', 'text/plain', 'anna'));
        self::assertProblem(400, [['header' => 'Caller-Identity', 'code' => 'header.not_valid']], $this->send('POST', '/writes', '{"writes": []}'));
    }

    public function testABodyOverTheLimitIsRefused(): void
    {
        // GIVEN
        $largest = str_pad('{"writes": [' . self::put('unit', 1, '{}') . ']}', WriteObjectsRequestResolver::MAX_BYTES);

        // THEN
        self::assertSame(200, $this->send('POST', '/writes', $largest, caller: 'anna')->getStatusCode());
        self::assertProblem(413, [], $this->send('POST', '/writes', $largest . ' ', caller: 'anna'));
    }

    private function together(string ...$writes): Response
    {
        return $this->send('POST', '/writes', '{"writes": [' . implode(', ', $writes) . ']}', caller: 'anna');
    }

    /** @return array<mixed> */
    private function object(string $type, int $number): array
    {
        return self::json($this->send('GET', \sprintf('/objects/%s/%s', $type, self::id($number))));
    }

    private static function put(string $type, int $number, string $content, string $more = ''): string
    {
        return \sprintf('{"put": {"type": "%s", "id": "%s", "content": %s%s}}', $type, self::id($number), $content, $more);
    }

    private static function delete(string $type, int $number): string
    {
        return \sprintf('{"delete": {"type": "%s", "id": "%s"}}', $type, self::id($number));
    }

    private static function id(int $number): string
    {
        return \sprintf('0195c1a2-7b3e-7f10-9c44-%012d', $number);
    }
}
