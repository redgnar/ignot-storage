<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Objects;

use App\Tests\UserInterface\Http\ApiTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class AuditTest extends ApiTestCase
{
    private const string PAGE = '/objects/page/0195c1a2-7b3e-7f10-9c44-000000000001';

    protected function setUp(): void
    {
        parent::setUp();
        $fields = '[{"name": "title", "kind": "text", "classification": "public", "description": "A title."}, {"name": "note", "kind": "text", "classification": "public", "description": "A note."}]';
        $this->send('POST', '/types', \sprintf('{"name": "page", "description": "A page.", "audited": true, "fields": %s}', $fields));
        $this->send('POST', '/types', \sprintf('{"name": "note", "description": "A note.", "fields": %s}', $fields));
        $this->send('PUT', self::PAGE, '{"title": "a"}', caller: 'anna');
        $this->send('PUT', self::PAGE, '{"title": "a"}', caller: 'ola');
        $this->send('PUT', self::PAGE, '{"title": "b", "note": "c"}', caller: 'jan');
    }

    public function testTheAuditIsReadPageByPage(): void
    {
        // WHEN
        $first = self::json($this->send('GET', self::PAGE . '/audit?limit=1'));
        self::assertIsInt($first['next']);
        $second = self::json($this->send('GET', self::PAGE . '/audit?limit=1&cursor=' . $first['next']));

        // THEN
        self::assertSame([[2, 'update', 2, 'jan', ['title', 'note']]], self::entries($first));
        self::assertSame([[1, 'create', 1, 'anna', ['title']]], self::entries($second));
        self::assertNull($second['next']);
        self::assertSame([2, 1], array_column(self::entries(self::json($this->send('GET', self::PAGE . '/audit?limit=2'))), 0));
        self::assertSame(['entries' => [], 'next' => null], self::json($this->send('GET', self::PAGE . '/audit?cursor=1')));
    }

    /** @param list<array<string, string>> $errors */
    #[DataProvider('refused')]
    public function testARefusalSaysWhatIsWrong(string $uri, int $status, array $errors): void
    {
        self::assertProblem($status, $errors, $this->send('GET', $uri));
    }

    /** @return iterable<string, array{string, int, list<array<string, string>>}> */
    public static function refused(): iterable
    {
        yield 'an object that is not there' => ['/objects/page/0195c1a2-7b3e-7f10-9c44-000000000009/audit', 404, []];
        yield 'a type that is not audited' => ['/objects/note/0195c1a2-7b3e-7f10-9c44-000000000001/audit', 409, []];
        yield 'a wrong id' => ['/objects/page/1/audit', 400, [['parameter' => 'id', 'code' => 'path.not_valid']]];
        yield 'a parameter that is not there' => [self::PAGE . '/audit?where=1', 400, [['parameter' => 'where', 'code' => 'query.unknown_parameter']]];
        yield 'a wrong page' => [self::PAGE . '/audit?limit=101&cursor=0', 400, [['parameter' => 'limit', 'code' => 'query.not_valid'], ['parameter' => 'cursor', 'code' => 'query.not_valid']]];
    }

    /**
     * @param array<mixed> $page
     *
     * @return list<list<mixed>>
     */
    private static function entries(array $page): array
    {
        self::assertIsArray($page['entries']);

        return array_map(static function (mixed $entry): array {
            self::assertIsArray($entry);
            self::assertIsArray($entry['changed']);

            return [$entry['change'], $entry['operation'], $entry['revision'], $entry['changed']['by'], $entry['fields']];
        }, array_values($page['entries']));
    }
}
