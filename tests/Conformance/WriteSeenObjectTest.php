<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Tests\StoredAccess;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\KernelInterface;

/** What somebody with a token writes, and what they are told. */
final class WriteSeenObjectTest extends ObjectsConformanceTestCase
{
    private const string SCAN = '0195c1a2-7b3e-7f10-9c44-000000000071';

    private const string TAKEN_SCAN = '0195c1a2-7b3e-7f10-9c44-000000000072';

    private const string NO_SCAN = '0195c1a2-7b3e-7f10-9c44-000000000073';

    private const string HIDDEN_SCAN = '0195c1a2-7b3e-7f10-9c44-000000000074';

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $text = ['kind' => 'text', 'max_length' => 40, 'filterable' => true];
        $field = self::field(...);
        $this->define('unit', [$field('name', $text)]);
        $this->define('person', [$field('name', $text), $field('unit', ['kind' => 'reference', 'to' => 'unit', 'filterable' => true])]);
        $this->define('unknown', [$field('name', $text)]);
        $this->define('note', [
            $field('title', $text),
            $field('unit', ['kind' => 'reference', 'to' => 'unit', 'filterable' => true]),
            $field('status', $text),
            $field('people', ['kind' => 'list', 'of' => ['kind' => 'reference', 'to' => 'person']]),
            $field('other', ['kind' => 'reference', 'to' => 'unknown']),
            $field('scan', ['kind' => 'file']),
            $field('number', $text),
            $field('size', ['kind' => 'integer'], 'internal'),
            $field('email', $text, 'pii'),
            $field('plan', ['kind' => 'file'], 'secret'),
            $field('code', $text, 'secret'),
        ], versioned: true, audited: true, unique: [['number'], ['code', 'title']]);

        foreach ([1, 2] as $unit) {
            $this->store('unit', $unit, ['name' => 'a']);
            $this->store('person', $unit, ['name' => 'a', 'unit' => self::id($unit)]);
            $this->store('unknown', $unit, ['name' => 'a']);
        }

        $this->store('person', 3, ['name' => 'a', 'unit' => self::id(2)]);

        foreach ([self::SCAN => 'scan', self::TAKEN_SCAN => 'scan', self::HIDDEN_SCAN => 'plan'] as $id => $field) {
            self::assertSame(201, $this->upload($id, $field));
        }

        $this->store('note', 1, self::stored(['title' => 'one', 'number' => 'n-1', 'email' => 'ada@example.org', 'size' => 3, 'code' => 'x', 'plan' => self::HIDDEN_SCAN, 'people' => [self::id(2)]]));
        $this->store('note', 2, self::stored(['title' => 'two', 'unit' => self::id(2), 'number' => 'n-2', 'code' => 'x', 'scan' => self::TAKEN_SCAN]));
        $this->store('note', 3, self::stored(['title' => 'three', 'status' => 'closed', 'number' => 'n-3']));
        $this->store('note', 4, self::stored([]));
        $this->delete($this->connection, 'note', 4);
        $this->token = $this->issue(['note' => self::rule(), 'unit' => ['classifications' => ['public' => 'show']], 'person' => ['filter' => 'unit == given.unit', 'classifications' => ['public' => 'show']]]);
    }

    public function testWhatIsNotSeenStaysAndTheActorIsTheAuthor(): void
    {
        // WHEN
        $answer = $this->put(1, ['title' => 'new', 'email' => '….org', 'size' => 3, 'scan' => self::SCAN]);

        // THEN
        self::assertSame([204, '2'], [$answer['status'], $answer['revision']]);
        self::assertJsonStringEqualsJsonString(json_encode(self::stored(['title' => 'new', 'email' => 'ada@example.org', 'size' => 3, 'code' => 'x', 'plan' => self::HIDDEN_SCAN, 'scan' => self::SCAN]), \JSON_THROW_ON_ERROR), (string) $this->contentOf('note', 1));
        self::assertSame([['somebody', 'u-17']], $this->connection->fetchAllNumeric('SELECT created_by, updated_by FROM data_note_objects WHERE id = ?', [self::id(1)]));
        self::assertSame('u-17', $this->connection->fetchOne('SELECT created_by FROM data_note_changes WHERE object_id = ? ORDER BY seq DESC LIMIT 1', [self::id(1)]));

        // WHEN
        $again = $this->put(1, ['title' => 'new', 'email' => '….org', 'scan' => self::SCAN], expected: 1);

        // THEN
        self::assertSame([204, '2'], [$again['status'], $again['revision']]);
    }

    public function testAnObjectIsCreatedWithinReachOnly(): void
    {
        // THEN
        self::assertSame(201, $this->put(9, ['title' => 'new'])['status']);
        self::assertSame([['', 'object.out_of_reach']], $this->put(8, ['unit' => self::id(2)])['errors']);
        self::assertFalse($this->connection->fetchOne('SELECT rev FROM data_note_objects WHERE id = ?', [self::id(8)]));
        self::assertSame(201, $this->put(7, ['status' => 'closed'])['status']);
        // It is there now, and its filter allows no change.
        self::assertSame(403, $this->put(7, ['status' => 'open'])['status']);
        self::assertSame(204, $this->put(7, ['status' => 'closed'])['status']);
    }

    public function testAChangeStartsAndEndsWithinReach(): void
    {
        // THEN
        self::assertSame(403, $this->put(3, ['title' => 'new', 'status' => 'open'])['status']);
        self::assertSame(403, $this->put(3, ['title' => 'new', 'nothing' => 1])['status']);
        self::assertSame(204, $this->put(3, ['title' => 'three', 'status' => 'closed', 'number' => 'n-3'])['status']);

        foreach ([['status' => 'closed'], ['unit' => self::id(2)], ['unit' => null]] as $content) {
            self::assertSame([['', 'object.out_of_reach']], $this->put(1, $content)['errors']);
        }

        self::assertEquals(1, $this->connection->fetchOne('SELECT rev FROM data_note_objects WHERE id = ?', [self::id(1)]));
    }

    public function testAnotherRevisionIsNamedBeforeAForbiddenChange(): void
    {
        // THEN
        self::assertSame(412, $this->put(1, ['size' => 4], expected: 7)['status']);
        self::assertSame([['/size', 'object.not_writable']], $this->put(1, ['size' => 4], expected: 1)['errors']);
        self::assertSame(412, $this->put(1, ['title' => 'new'], expected: 7)['status']);
        self::assertSame(412, $this->put(9, [], expected: 7)['status']);
    }

    /**
     * @param array<string, mixed> $hidden
     * @param array<string, mixed> $absent the same about what is not there
     */
    #[DataProvider('hidden')]
    public function testWhatIsHiddenIsAnsweredLikeWhatIsNotThere(int $status, array $hidden, array $absent, string $pointer): void
    {
        // WHEN
        $one = $this->put(1, $hidden);
        $other = $this->put(1, $absent);

        // THEN
        self::assertSame([$status, $status], [$one['status'], $other['status']], $one['body']);
        self::assertSame(array_map(static fn(array $error): array => [$pointer, $error[1]], $other['errors']), $one['errors']);
        $text = static fn(string $body): string => (string) preg_replace('/"pointer":"[^"]*"/', '', $body);
        self::assertSame($text($other['body']), $text($one['body']));
    }

    /** @return iterable<string, array{int, array<string, mixed>, array<string, mixed>, string}> */
    public static function hidden(): iterable
    {
        yield 'a reference to a hidden object' => [422, ['people' => [self::id(1), self::id(2), self::id(3)]], ['people' => [self::id(1), self::id(2), self::id(99)]], '/people/2'];
        yield 'an object of a type they do not know' => [422, ['other' => self::id(1)], ['other' => self::id(99)], '/other'];
        yield 'a file of a hidden object' => [422, ['scan' => self::TAKEN_SCAN], ['scan' => self::NO_SCAN], '/scan'];
        yield 'a file in a hidden field of this object' => [422, ['scan' => self::HIDDEN_SCAN], ['scan' => self::NO_SCAN], '/scan'];
        yield 'a hidden field' => [422, ['code' => 'x'], ['nothing' => 'x'], '/code'];
    }

    public function testAnIdThatIsTakenSaysNotByWhat(): void
    {
        // WHEN
        [$hidden, $deleted] = [$this->put(2, ['title' => 'x']), $this->put(4, ['title' => 'x'])];

        // THEN
        self::assertSame([409, 409], [$hidden['status'], $deleted['status']]);
        self::assertSame(str_replace(self::id(2), self::id(4), $hidden['body']), $deleted['body']);

        // GIVEN
        $this->token = $this->issue(['note' => ['may' => ['change' => (object) []]] + self::rule()]);

        // WHEN
        $answers = array_map(fn(int $number): array => $this->put($number, ['title' => 'x', 'nothing' => 1], expected: 1), [2, 4, 9]);

        // THEN
        self::assertSame([404, 404, 404], array_column($answers, 'status'));
        self::assertSame(str_replace(self::id(2), self::id(9), $answers[0]['body']), $answers[2]['body']);
        self::assertSame(str_replace(self::id(4), self::id(9), $answers[1]['body']), $answers[2]['body']);
    }

    public function testADeletedObjectIsGoneWhereNothingIsHiddenByAFilter(): void
    {
        // GIVEN
        $this->token = $this->issue(['note' => array_diff_key(self::rule(), ['filter' => true])]);

        // THEN
        self::assertSame(410, $this->put(4, [])['status']);
    }

    public function testAValueThatIsTakenNamesNeitherItsHolderNorAHiddenField(): void
    {
        // WHEN
        $answer = $this->put(1, ['number' => 'n-2', 'title' => 'two']);

        // THEN
        self::assertSame([409, [['/number', 'object.value_taken'], ['/title', 'object.value_taken']]], [$answer['status'], $answer['errors']]);
        self::assertStringNotContainsString('ids', $answer['body']);
        self::assertStringNotContainsString(self::id(2), $answer['body']);
        self::assertStringNotContainsString('code', str_replace('"code"', '', $answer['body']));
    }

    public function testNothingIsWrittenWithoutARight(): void
    {
        foreach ([['classifications' => ['public' => 'show']], ['classifications' => ['public' => 'write'], 'may' => (object) []], ['classifications' => ['public' => 'write'], 'may' => ['delete' => (object) []]]] as $rule) {
            // GIVEN
            $this->token = $this->issue(['note' => $rule]);

            // THEN
            self::assertSame([403, 403, 403], array_map(fn(int $number): int => $this->put($number, ['title' => 'x'])['status'], [1, 4, 9]));
        }

        self::assertSame(404, $this->put(1, ['name' => 'x'], type: 'unit')['status']);
    }

    /**
     * @param array<string, mixed> $about
     *
     * @return array<string, mixed>
     */
    private static function field(string $name, array $about, string $classification = 'public'): array
    {
        return ['name' => $name, 'classification' => $classification] + $about;
    }

    /** @param array<string, mixed> $content */
    private function store(string $type, int $number, array $content): void
    {
        $this->write($this->connection, $type, $number, json_encode((object) $content, \JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, mixed> $content
     *
     * @return array<string, mixed>
     */
    private static function stored(array $content): array
    {
        return $content + ['unit' => self::id(1), 'status' => 'open'];
    }

    /** @return array<string, mixed> */
    private static function rule(): array
    {
        return [
            'filter' => 'unit == given.unit',
            'classifications' => ['public' => 'write', 'internal' => 'show', 'pii' => 'mask'],
            'may' => ['create' => (object) [], 'change' => ['filter' => "status == 'open'"]],
        ];
    }

    /** @param array<string, array<string, mixed>> $types */
    private function issue(array $types): string
    {
        return StoredAccess::in(self::getContainer())->token('writer', $types, ['unit' => self::id(1)]);
    }

    /**
     * @param array<string, mixed> $content
     *
     * @return array{status: int, revision: ?string, errors: list<array{string, string}>, body: string}
     */
    private function put(int $number, array $content, ?int $expected = null, string $type = 'note'): array
    {
        $server = ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->token, 'CONTENT_TYPE' => 'application/json'] + ($expected === null ? [] : ['HTTP_EXPECTED_REVISION' => (string) $expected]);
        $response = self::bootedKernel()->handle(Request::create(\sprintf('/objects/%s/%s', $type, self::id($number)), 'PUT', server: $server, content: json_encode((object) ($type === 'note' ? self::stored($content) : $content), \JSON_THROW_ON_ERROR)));
        $body = (string) $response->getContent();
        /** @var array{errors?: list<array{pointer: string, code: string}>}|null $answer */
        $answer = json_decode($body, true);

        return [
            'status' => $response->getStatusCode(),
            'revision' => $response->headers->get('Object-Revision'),
            'errors' => array_map(static fn(array $error): array => [$error['pointer'], $error['code']], $answer['errors'] ?? []),
            'body' => $body,
        ];
    }

    private function upload(string $id, string $field): int
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'file');
        file_put_contents($path, 'bytes');
        $file = new UploadedFile($path, 'plan.pdf', 'application/pdf', test: true);

        return self::bootedKernel()->handle(Request::create(\sprintf('/files/note/%s?field=%s', $id, $field), 'PUT', files: ['file' => $file], server: ['HTTP_CALLER_IDENTITY' => 'anna', 'CONTENT_TYPE' => 'multipart/form-data']))->getStatusCode();
    }

    private static function bootedKernel(): KernelInterface
    {
        return self::$kernel ?? self::fail('There is no kernel.');
    }
}
