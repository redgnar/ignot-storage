<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Objects;

use App\Tests\UserInterface\Http\ApiTestCase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

final class DeleteObjectTest extends ApiTestCase
{
    private const string ID = '0195c1a2-7b3e-7f10-9c44-000000000001';

    private const string PAGE = '/objects/page/' . self::ID;

    private const string NOTE = '/objects/note/' . self::ID;

    protected function setUp(): void
    {
        parent::setUp();
        $this->send('POST', '/types', '{"name": "page", "description": "A page.", "versioned": true, "audited": true, "erasable": true, "fields": [{"name": "title", "kind": "text", "classification": "public", "description": "A title."}]}');
        $this->send('POST', '/types', '{"name": "note", "description": "A note.", "fields": [{"name": "page", "kind": "reference", "to": "page", "classification": "public", "description": "A page."}]}');
        $this->send('PUT', self::PAGE, '{"title": "a"}', caller: 'anna');
        $this->send('PUT', self::NOTE, '{}', caller: 'anna');
    }

    public function testADeletedObjectIsGoneUntilItIsRestored(): void
    {
        // WHEN
        $deleted = $this->send('DELETE', self::PAGE, caller: 'jan', headers: ['Expected-Revision' => '1']);
        $again = $this->send('DELETE', self::PAGE, caller: 'ewa', headers: ['Expected-Revision' => '1']);

        // THEN
        self::assertSame([204, '', '2'], [$deleted->getStatusCode(), $deleted->getContent(), $deleted->headers->get('Object-Revision')]);
        self::assertSame([204, '2'], [$again->getStatusCode(), $again->headers->get('Object-Revision')]);
        self::assertProblem(410, [], $this->send('GET', self::PAGE));
        self::assertProblem(410, [], $this->send('PUT', self::PAGE, '{"title": "b"}', caller: 'jan'));
        self::assertSame([], self::json($this->send('GET', '/objects/page'))['objects']);
        self::assertNull(self::json($this->send('GET', self::PAGE . '/revisions/2'))['content']);
        self::assertSame([['revision' => 2, 'has_content' => false], ['revision' => 1, 'has_content' => true]], $this->listed(self::PAGE . '/revisions', 'revisions', 'revision', 'has_content'));
        self::assertSame([], $this->listed(self::PAGE . '/revisions?cursor=1', 'revisions'));
        self::assertSame([['operation' => 'delete', 'fields' => ['title']], ['operation' => 'create', 'fields' => ['title']]], $this->listed(self::PAGE . '/audit', 'entries', 'operation', 'fields'));
        self::assertSame([['operation' => 'create'], ['operation' => 'delete']], $this->listed('/changes/page', 'changes', 'operation'));
        self::assertProblem(409, [], $this->send('POST', self::PAGE . '/revisions/2/restore', caller: 'anna'));

        // WHEN
        $restored = $this->send('POST', self::PAGE . '/revisions/1/restore', caller: 'anna');

        // THEN
        self::assertSame([200, '{"not_restored":[]}', '3'], [$restored->getStatusCode(), $restored->getContent(), $restored->headers->get('Object-Revision')]);
        self::assertSame(['title' => 'a'], self::json($this->send('GET', self::PAGE))['content']);
    }

    public function testAnErasedObjectCannotComeBack(): void
    {
        // WHEN
        $erased = $this->send('DELETE', self::PAGE . '?erase=true', caller: 'jan');

        // THEN
        self::assertSame([204, '2'], [$erased->getStatusCode(), $erased->headers->get('Object-Revision')]);
        self::assertProblem(409, [], $this->send('POST', self::PAGE . '/revisions/1/restore', caller: 'anna'));
        self::assertNull(self::json($this->send('GET', self::PAGE . '/revisions/1'))['content']);
        self::assertSame([['operation' => 'erase'], ['operation' => 'create']], $this->listed(self::PAGE . '/audit', 'entries', 'operation'));
    }

    public function testWhatWentWithAnObjectIsNamedOrComesBackWithIt(): void
    {
        // GIVEN
        $line = '{"name": "line", "description": "A line.", "versioned": true, "erasable": true, "fields": [{"name": "page", "kind": "reference", "to": "page", "on_delete": "cascade", "required": true, "classification": "public", "description": "A page."}, {"name": "number", "kind": "integer", "filterable": true, "classification": "public", "description": "A number."}], "unique": [["number"]]}';
        self::assertSame(201, $this->send('POST', '/types', $line)->getStatusCode());
        $ids = ['0195c1a2-7b3e-7f10-9c44-000000000011', '0195c1a2-7b3e-7f10-9c44-000000000012'];

        foreach ($ids as $number => $id) {
            $this->send('PUT', '/objects/line/' . $id, \sprintf('{"page": "%s", "number": %d}', self::ID, $number), caller: 'anna');
        }

        $this->send('DELETE', self::PAGE, caller: 'jan');

        // WHEN
        $alone = self::json($this->send('POST', self::PAGE . '/revisions/1/restore', caller: 'anna'));

        // THEN
        self::assertSame(['not_restored' => [['type' => 'line', 'ids' => $ids, 'code' => 'restore.not_asked', 'message' => 'They were deleted with it, and "with=deleted" brings them back.']]], $alone);

        // WHEN
        $other = '0195c1a2-7b3e-7f10-9c44-000000000013';
        $this->send('PUT', '/objects/line/' . $other, \sprintf('{"page": "%s", "number": 1}', self::ID), caller: 'anna');
        $refused = $this->send('POST', self::PAGE . '/revisions/1/restore?with=deleted', caller: 'anna');
        $this->send('DELETE', '/objects/line/' . $other, caller: 'anna');
        $restored = $this->send('POST', self::PAGE . '/revisions/1/restore?with=deleted', caller: 'anna');

        // THEN
        self::assertProblem(409, [['type' => 'line', 'id' => $ids[1], 'pointer' => '/number', 'ids' => [$other], 'code' => 'object.value_taken']], $refused);
        self::assertSame([200, '{"not_restored":[]}', '3'], [$restored->getStatusCode(), $restored->getContent(), $restored->headers->get('Object-Revision')]);
        self::assertSame(200, $this->send('GET', '/objects/line/' . $ids[1])->getStatusCode());
    }

    public function testADeletionFromBeforeTheUpgradeIsNotUndoneByHalf(): void
    {
        // GIVEN
        $this->send('DELETE', self::PAGE, caller: 'jan');
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $connection->executeStatement('DELETE FROM data_page_deletions');

        // WHEN
        $with = $this->send('POST', self::PAGE . '/revisions/1/restore?with=deleted', caller: 'anna');
        $alone = self::json($this->send('POST', self::PAGE . '/revisions/1/restore', caller: 'anna'));

        // THEN
        self::assertProblem(409, [], $with);
        self::assertIsArray($alone['not_restored']);
        self::assertSame([['code' => 'restore.not_known']], array_map(static fn(mixed $one): array => array_diff_key((array) $one, ['message' => true]), $alone['not_restored']));
    }

    public function testAWriteBringsADeletedObjectBackWhenItSaysSo(): void
    {
        // GIVEN
        $this->send('DELETE', self::PAGE, caller: 'jan');
        $this->send('DELETE', self::NOTE, caller: 'jan');

        // WHEN
        $wrong = $this->send('PUT', self::PAGE . '?restore=true', '{"title": "b"}', caller: 'anna', headers: ['Expected-Revision' => '1']);
        $restored = $this->send('PUT', self::PAGE . '?restore=true', '{"title": "b"}', caller: 'anna', headers: ['Expected-Revision' => '2']);
        $again = $this->send('PUT', self::PAGE . '?restore=true', '{"title": "b"}', caller: 'anna', headers: ['Expected-Revision' => '2']);

        // THEN
        self::assertProblem(412, [], $wrong);
        self::assertSame([204, '3', 204, '3'], [$restored->getStatusCode(), $restored->headers->get('Object-Revision'), $again->getStatusCode(), $again->headers->get('Object-Revision')]);
        self::assertSame([['operation' => 'restore'], ['operation' => 'delete'], ['operation' => 'create']], $this->listed(self::PAGE . '/audit', 'entries', 'operation'));
        self::assertSame([['restored_from' => null]], \array_slice($this->listed(self::PAGE . '/revisions', 'revisions', 'restored_from'), 0, 1));
        self::assertProblem(410, [], $this->send('PUT', self::NOTE . '?restore=true', '{}', caller: 'anna'));
        self::assertSame(201, $this->send('PUT', '/objects/page/0195c1a2-7b3e-7f10-9c44-000000000008?restore=true', '{}', caller: 'anna')->getStatusCode());
        self::assertProblem(400, [['parameter' => 'restore', 'code' => 'query.not_valid']], $this->send('PUT', self::PAGE . '?restore=', '{}', caller: 'anna'));
        self::assertProblem(400, [['parameter' => 'erase', 'code' => 'query.unknown_parameter']], $this->send('PUT', self::PAGE . '?erase=true', '{}', caller: 'anna'));

        // WHEN
        $this->send('DELETE', self::PAGE . '?erase=true', caller: 'jan');

        // THEN
        self::assertProblem(410, [], $this->send('PUT', self::PAGE . '?restore=true', '{"title": "b"}', caller: 'anna'));
    }

    public function testWhatPointsAtTheObjectIsNamed(): void
    {
        // GIVEN
        $this->send('PUT', self::NOTE, '{"page": "' . self::ID . '"}', caller: 'anna');

        // WHEN
        $refusal = $this->send('DELETE', self::PAGE . '?erase=true', caller: 'jan');

        // THEN
        self::assertProblem(409, [['type' => 'note', 'field' => 'page', 'ids' => [self::ID], 'code' => 'object.referenced']], $refusal);
        self::assertSame(200, $this->send('GET', self::PAGE)->getStatusCode());
    }

    public function testReferrersSayWhatADeletionWouldDo(): void
    {
        // GIVEN
        $this->send('POST', '/types', '{"name": "line", "description": "A line.", "erasable": true, "fields": [{"name": "page", "kind": "reference", "to": "page", "on_delete": "cascade", "required": true, "classification": "public", "description": "A page."}]}');
        $this->send('PUT', '/objects/line/' . self::ID, '{"page": "' . self::ID . '"}', caller: 'anna');

        // WHEN
        $referrers = $this->send('GET', self::PAGE . '/referrers');

        // THEN
        self::assertSame(200, $referrers->getStatusCode());
        self::assertProblem(400, [['parameter' => 'limit', 'code' => 'query.unknown_parameter']], $this->send('GET', self::PAGE . '/referrers?limit=100'));
        self::assertSame(['referrers' => [
            ['type' => 'line', 'field' => 'page', 'on_delete' => 'cascade', 'ids' => [self::ID]],
            ['type' => 'note', 'field' => 'page', 'on_delete' => 'refuse', 'ids' => []],
        ]], self::json($referrers));

        // WHEN
        $this->send('DELETE', self::PAGE, caller: 'jan');

        // THEN
        self::assertProblem(410, [], $this->send('GET', '/objects/line/' . self::ID));
        self::assertProblem(410, [], $this->send('GET', self::PAGE . '/referrers'));
        self::assertProblem(404, [], $this->send('GET', '/objects/page/0195c1a2-7b3e-7f10-9c44-000000000009/referrers'));
    }

    public function testADeletionThatWouldChangeTooMuchIsRefused(): void
    {
        // GIVEN
        $this->send('POST', '/types', '{"name": "line", "description": "A line.", "erasable": true, "fields": [{"name": "page", "kind": "reference", "to": "page", "on_delete": "cascade", "required": true, "classification": "public", "description": "A page."}]}');
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        foreach (range(1, 1000) as $number) {
            $id = \sprintf('0195c1a2-7b3e-7f10-9c44-%012d', $number);
            $connection->insert('data_line_objects', ['id' => $id, 'rev' => 1, 'owner_id' => self::ID, 'created_at' => '2026-12-30 12:00:00', 'created_by' => 'x', 'updated_at' => '2026-12-30 12:00:00', 'updated_by' => 'x']);
            $connection->insert('data_line_v1', ['id' => $id, 'page' => self::ID]);
        }

        // WHEN
        $refusal = $this->send('DELETE', self::PAGE, caller: 'jan');

        // THEN
        self::assertProblem(409, [], $refusal);
        self::assertSame(200, $this->send('GET', self::PAGE)->getStatusCode());
    }

    /**
     * @param array<string, string> $headers
     * @param list<array<string, string>> $errors
     */
    #[DataProvider('refused')]
    public function testADeletionIsRefusedAndChangesNothing(string $uri, ?string $caller, array $headers, int $status, array $errors): void
    {
        self::assertProblem($status, $errors, $this->send('DELETE', $uri, caller: $caller, headers: $headers));
        self::assertSame([200, 200], [$this->send('GET', self::PAGE)->getStatusCode(), $this->send('GET', self::NOTE)->getStatusCode()]);
    }

    /** @return iterable<string, array{string, string|null, array<string, string>, int, list<array<string, string>>}> */
    public static function refused(): iterable
    {
        yield 'another revision' => [self::PAGE, 'jan', ['Expected-Revision' => '2'], 412, []];
        yield 'a type that is not erasable' => [self::NOTE . '?erase=true', 'jan', [], 409, []];
        yield 'an object that never was' => ['/objects/page/0195c1a2-7b3e-7f10-9c44-000000000009', 'jan', [], 404, []];
        yield 'an unknown type' => ['/objects/book/' . self::ID, 'jan', [], 404, []];
        yield 'nobody who deletes' => ['/objects/page/x', null, [], 400, [['parameter' => 'id', 'code' => 'path.not_valid'], ['header' => 'Caller-Identity', 'code' => 'header.not_valid']]];
        yield 'an unknown parameter' => [self::PAGE . '?ersae=true', 'jan', [], 400, [['parameter' => 'ersae', 'code' => 'query.unknown_parameter']]];
        yield 'erase without a value' => [self::PAGE . '?erase', 'jan', [], 400, [['parameter' => 'erase', 'code' => 'query.not_valid']]];
        yield 'erase that is empty' => [self::PAGE . '?erase=', 'jan', [], 400, [['parameter' => 'erase', 'code' => 'query.not_valid']]];
        yield 'erase that is neither' => [self::PAGE . '?erase=maybe', 'jan', [], 400, [['parameter' => 'erase', 'code' => 'query.not_valid']]];
    }

    /** @return list<array<mixed>> */
    private function listed(string $uri, string $member, string ...$members): array
    {
        $entries = self::json($this->send('GET', $uri))[$member];
        self::assertIsArray($entries);

        return array_map(static fn(mixed $entry): array => array_replace(array_flip($members), array_intersect_key((array) $entry, array_flip($members))), array_values($entries));
    }
}
