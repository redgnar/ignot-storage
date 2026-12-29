<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Objects;

use App\Tests\UserInterface\Http\ApiTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class RevisionsTest extends ApiTestCase
{
    private const string PAGE = '/objects/page/0195c1a2-7b3e-7f10-9c44-000000000001';

    protected function setUp(): void
    {
        parent::setUp();
        $fields = '[{"name": "title", "kind": "text", "classification": "public", "description": "A title."}, {"name": "note", "kind": "text", "classification": "public", "description": "A note."}]';
        $this->send('POST', '/types', \sprintf('{"name": "page", "description": "A page.", "versioned": true, "fields": %s}', $fields));
        $this->send('POST', '/types', \sprintf('{"name": "note", "description": "A note.", "fields": %s}', $fields));
        $this->send('PUT', self::PAGE, '{"title": "a", "note": "<ż>"}', caller: 'anna');
        $this->send('PUT', self::PAGE, '{"title": "b"}', caller: 'jan', headers: ['Keep-Revision' => 'false']);
        $this->send('PUT', self::PAGE, '{"title": "c"}', caller: 'ewa');
    }

    public function testTheHistoryIsReadPageByPage(): void
    {
        // WHEN
        $first = self::json($this->send('GET', self::PAGE . '/revisions?limit=1'));
        self::assertIsInt($first['next']);
        $second = self::json($this->send('GET', self::PAGE . '/revisions?limit=1&cursor=' . $first['next']));

        // THEN
        self::assertSame([[3, 'ewa']], self::authors($first));
        self::assertSame([[1, 'anna']], self::authors($second));
        self::assertNull($second['next']);
        self::assertSame([[3, 'ewa'], [1, 'anna']], self::authors(self::json($this->send('GET', self::PAGE . '/revisions'))));
    }

    public function testARevisionHasTheContentOfItsTime(): void
    {
        // WHEN
        $response = $this->send('GET', self::PAGE . '/revisions/1');
        $revision = self::json($response);

        // THEN
        self::assertSame(['id', 'revision', 'changed', 'content'], array_keys($revision));
        self::assertSame(['0195c1a2-7b3e-7f10-9c44-000000000001', 1], [$revision['id'], $revision['revision']]);
        self::assertIsArray($revision['changed']);
        self::assertSame('anna', $revision['changed']['by']);
        self::assertSame(['title' => 'a', 'note' => '<ż>'], $revision['content']);
        self::assertStringContainsString('<ż>', (string) $response->getContent());
        self::assertSame(['title' => 'c', 'note' => null], self::json($this->send('GET', self::PAGE . '/revisions/3'))['content']);
    }

    public function testAnObjectWithoutAKeptRevisionHasAnEmptyHistory(): void
    {
        // GIVEN
        $address = '/objects/page/0195c1a2-7b3e-7f10-9c44-000000000002';
        $this->send('PUT', $address, '{}', caller: 'anna', headers: ['Keep-Revision' => 'false']);

        // THEN
        self::assertSame(['revisions' => [], 'next' => null], self::json($this->send('GET', $address . '/revisions')));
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
        $number = [['parameter' => 'revision', 'code' => 'path.not_valid']];
        yield 'a revision that was not kept' => [self::PAGE . '/revisions/2', 404, []];
        yield 'a revision that is not there yet' => [self::PAGE . '/revisions/2147483647', 404, []];
        yield 'a number no revision can have' => [self::PAGE . '/revisions/2147483648', 400, $number];
        yield 'no number' => [self::PAGE . '/revisions/last', 400, $number];
        yield 'an object that is not there' => ['/objects/page/0195c1a2-7b3e-7f10-9c44-000000000009/revisions', 404, []];
        yield 'a type that is not there' => ['/objects/other/0195c1a2-7b3e-7f10-9c44-000000000001/revisions', 404, []];
        yield 'the history in a type that is not versioned' => ['/objects/note/0195c1a2-7b3e-7f10-9c44-000000000001/revisions', 409, []];
        yield 'a revision in a type that is not versioned' => ['/objects/note/0195c1a2-7b3e-7f10-9c44-000000000001/revisions/1', 409, []];
        yield 'a wrong id' => ['/objects/page/1/revisions', 400, [['parameter' => 'id', 'code' => 'path.not_valid']]];
        yield 'a parameter that is not there' => [self::PAGE . '/revisions?where=1', 400, [['parameter' => 'where', 'code' => 'query.unknown_parameter']]];
        yield 'too long a page' => [self::PAGE . '/revisions?limit=101', 400, [['parameter' => 'limit', 'code' => 'query.not_valid']]];
        yield 'a cursor over the limit' => [self::PAGE . '/revisions?cursor=2147483648', 400, [['parameter' => 'cursor', 'code' => 'query.not_valid']]];
        yield 'a cursor that is no number' => [self::PAGE . '/revisions?cursor=a', 400, [['parameter' => 'cursor', 'code' => 'query.not_valid']]];
    }

    /**
     * @param array<mixed> $page
     *
     * @return list<array{mixed, mixed}>
     */
    private static function authors(array $page): array
    {
        self::assertIsArray($page['revisions']);

        return array_map(static function (mixed $revision): array {
            self::assertIsArray($revision);
            self::assertIsArray($revision['changed']);

            return [$revision['revision'], $revision['changed']['by']];
        }, array_values($page['revisions']));
    }
}
