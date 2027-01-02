<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Objects;

use App\Tests\UserInterface\Http\ApiTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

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
        $this->send('PUT', self::PAGE, '{"title": "b"}', caller: 'jan');
        $this->send('PUT', self::PAGE, '{"title": "c"}', caller: 'ewa');
    }

    public function testTheHistoryIsReadPageByPage(): void
    {
        // WHEN
        $first = self::json($this->send('GET', self::PAGE . '/revisions?limit=2'));
        self::assertIsInt($first['next']);
        $second = self::json($this->send('GET', self::PAGE . '/revisions?limit=2&cursor=' . $first['next']));

        // THEN
        self::assertSame([[3, 'ewa'], [2, 'jan']], self::authors($first));
        self::assertSame([[1, 'anna']], self::authors($second));
        self::assertNull($second['next']);
        self::assertSame([[3, 'ewa'], [2, 'jan'], [1, 'anna']], self::authors(self::json($this->send('GET', self::PAGE . '/revisions'))));
    }

    public function testARevisionHasTheContentOfItsTime(): void
    {
        // WHEN
        $response = $this->send('GET', self::PAGE . '/revisions/1');
        $revision = self::json($response);

        // THEN
        self::assertSame(['id', 'revision', 'changed', 'restored_from', 'has_migrated', 'content'], array_keys($revision));
        self::assertSame(['0195c1a2-7b3e-7f10-9c44-000000000001', 1], [$revision['id'], $revision['revision']]);
        self::assertIsArray($revision['changed']);
        self::assertSame('anna', $revision['changed']['by']);
        self::assertSame(['title' => 'a', 'note' => '<ż>'], $revision['content']);
        self::assertStringContainsString('<ż>', (string) $response->getContent());
        self::assertSame(['title' => 'c', 'note' => null], self::json($this->send('GET', self::PAGE . '/revisions/3'))['content']);
        self::assertFalse($revision['has_migrated']);
        self::assertProblem(404, [], $this->send('GET', self::PAGE . '/revisions/1?content=migrated'));
        self::assertSame(400, $this->send('GET', self::PAGE . '/revisions/1?content=other')->getStatusCode());
    }

    public function testARevisionThatPointsAtNothingIsNotRestored(): void
    {
        // GIVEN
        $target = '0195c1a2-7b3e-7f10-9c44-000000000001';
        $this->send('POST', '/types', '{"name": "link", "description": "A link.", "versioned": true, "fields": [{"name": "page", "kind": "reference", "to": "page", "classification": "public", "description": "A page."}]}');
        $refused = $this->send('PUT', '/objects/link/' . $target, '{"page": "0195c1a2-7b3e-7f10-9c44-000000000002"}', caller: 'anna');
        $this->send('PUT', '/objects/link/' . $target, \sprintf('{"page": "/objects/page/%s"}', $target), caller: 'anna');
        $this->send('PUT', '/objects/link/' . $target, '{}', caller: 'anna');
        $deleted = $this->send('DELETE', '/objects/page/' . $target, caller: 'anna');

        // THEN
        $errors = [['pointer' => '/page', 'code' => 'object.no_such_target']];
        self::assertSame(204, $deleted->getStatusCode(), (string) $deleted->getContent());
        self::assertProblem(422, $errors, $refused);
        self::assertSame(['page' => $target], self::json($this->send('GET', '/objects/link/' . $target . '/revisions/1'))['content']);
        self::assertProblem(409, $errors, $this->restore('/objects/link/' . $target . '/revisions/1/restore', []));
    }

    public function testARestoredRevisionIsTheContentAgain(): void
    {
        // WHEN
        $restored = $this->restore(self::PAGE . '/revisions/1/restore', ['Expected-Revision' => '3']);

        // THEN
        self::assertSame([200, '{"not_restored":[]}', '4'], [$restored->getStatusCode(), $restored->getContent(), $restored->headers->get('Object-Revision')]);
        $object = self::json($this->send('GET', self::PAGE));
        self::assertSame([4, ['title' => 'a', 'note' => '<ż>']], [$object['revision'], $object['content']]);
        self::assertSame(1, self::json($this->send('GET', self::PAGE . '/revisions/4'))['restored_from']);
        $history = self::json($this->send('GET', self::PAGE . '/revisions'));
        self::assertSame([[4, 'ola'], [3, 'ewa'], [2, 'jan'], [1, 'anna']], self::authors($history));
        self::assertIsArray($history['revisions']);
        self::assertSame([1, null, null, null], array_column($history['revisions'], 'restored_from'));
    }

    /**
     * @param array<string, string> $headers
     * @param list<array<string, string>> $errors
     */
    #[DataProvider('refusedRestores')]
    public function testARestoreIsRefusedAndChangesNothing(string $uri, array $headers, int $status, array $errors): void
    {
        self::assertProblem($status, $errors, $this->restore($uri, $headers));
        self::assertSame(3, self::json($this->send('GET', self::PAGE))['revision']);
    }

    /** @return iterable<string, array{string, array<string, string>, int, list<array<string, string>>}> */
    public static function refusedRestores(): iterable
    {
        yield 'a revision that is not there' => [self::PAGE . '/revisions/4/restore', [], 404, []];
        yield 'an object that is not there' => ['/objects/page/0195c1a2-7b3e-7f10-9c44-000000000009/revisions/1/restore', [], 404, []];
        yield 'a type that is not versioned' => ['/objects/note/0195c1a2-7b3e-7f10-9c44-000000000001/revisions/1/restore', [], 409, []];
        yield 'another revision than expected' => [self::PAGE . '/revisions/1/restore', ['Expected-Revision' => '2'], 412, []];
        yield 'an expectation that is no number' => [self::PAGE . '/revisions/1/restore', ['Expected-Revision' => 'a'], 400, [['header' => 'Expected-Revision', 'code' => 'header.not_valid']]];
        yield 'a revision that only begins with a number' => [self::PAGE . '/revisions/1a/restore', [], 400, [['parameter' => 'revision', 'code' => 'path.not_valid']]];
        yield 'another thing to restore with it' => [self::PAGE . '/revisions/1/restore?with=all', [], 400, [['parameter' => 'with', 'code' => 'query.not_valid']]];
        yield 'nothing to restore with it' => [self::PAGE . '/revisions/1/restore?with=', [], 400, [['parameter' => 'with', 'code' => 'query.not_valid']]];
        yield 'an unknown parameter' => [self::PAGE . '/revisions/1/restore?erase=true', [], 400, [['parameter' => 'erase', 'code' => 'query.unknown_parameter']]];
        yield 'a revision that is not there, with what was deleted' => [self::PAGE . '/revisions/4/restore?with=deleted', [], 404, []];
        yield 'an object that is not there, with what was deleted' => ['/objects/page/0195c1a2-7b3e-7f10-9c44-000000000009/revisions/1/restore?with=deleted', [], 404, []];
        yield 'a type that is not versioned, with what was deleted' => ['/objects/note/0195c1a2-7b3e-7f10-9c44-000000000001/revisions/1/restore?with=deleted', [], 409, []];
        yield 'another revision than expected, with what was deleted' => [self::PAGE . '/revisions/1/restore?with=deleted', ['Expected-Revision' => '2'], 412, []];
        yield 'everything wrong at once' => ['/objects/page/1/revisions/0/restore', ['Caller-Identity' => ' ', 'Expected-Revision' => 'a'], 400, [
            ['parameter' => 'id', 'code' => 'path.not_valid'],
            ['parameter' => 'revision', 'code' => 'path.not_valid'],
            ['header' => 'Caller-Identity', 'code' => 'header.not_valid'],
            ['header' => 'Expected-Revision', 'code' => 'header.not_valid'],
        ]];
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
        yield 'a revision that is not there yet' => [self::PAGE . '/revisions/2147483647', 404, []];
        yield 'a number no revision can have' => [self::PAGE . '/revisions/2147483648', 400, $number];
        yield 'no number' => [self::PAGE . '/revisions/3abc', 400, $number];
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

    /** @param array<string, string> $headers */
    private function restore(string $uri, array $headers): Response
    {
        return $this->send('POST', $uri, headers: $headers + ['Caller-Identity' => 'ola']);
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
