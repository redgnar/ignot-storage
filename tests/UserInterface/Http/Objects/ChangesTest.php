<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Objects;

use App\Tests\UserInterface\Http\ApiTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

final class ChangesTest extends ApiTestCase
{
    private const string FIRST = '0195c1a2-7b3e-7f10-9c44-000000000001';

    private const string SECOND = '0195c1a2-7b3e-7f10-9c44-000000000002';

    protected function setUp(): void
    {
        parent::setUp();
        $fields = '[{"name": "title", "kind": "text", "classification": "public", "description": "A title."}]';
        $this->send('POST', '/types', \sprintf('{"name": "page", "description": "A page.", "fields": %s}', $fields));
        $this->send('POST', '/types', \sprintf('{"name": "note", "description": "A note.", "fields": %s}', $fields));
        $this->send('PUT', '/objects/page/' . self::SECOND, '{"title": "a"}', caller: 'anna');
        $this->send('PUT', '/objects/page/' . self::FIRST, '{"title": "a"}', caller: 'anna');
        $this->send('PUT', '/objects/page/' . self::SECOND, '{"title": "b"}', caller: 'anna');
    }

    public function testAReaderGoesOnFromTheLastAnswer(): void
    {
        // WHEN
        $first = self::json($this->send('GET', '/changes/page?limit=2'));
        self::assertIsString($first['last']);
        $second = self::json($this->send('GET', '/changes/page?limit=1&after=' . $first['last']));

        // THEN
        self::assertSame([['create', self::SECOND, 1], ['create', self::FIRST, 1]], self::changes($first));
        self::assertSame(['v1.2', true], [$first['last'], $first['more']]);
        self::assertSame([['update', self::SECOND, 2]], self::changes($second));
        self::assertSame(['v1.3', false], [$second['last'], $second['more']]);
        self::assertSame(['changes' => [], 'last' => 'v1.3', 'more' => false], self::json($this->send('GET', '/changes/page?after=v1.3')));
        self::assertSame(['changes' => [], 'last' => '0', 'more' => false], self::json($this->send('GET', '/changes/note')));
    }

    public function testAReaderCanStartFromNow(): void
    {
        // WHEN
        $now = self::json($this->send('GET', '/changes/page?after=latest'));
        $this->send('PUT', '/objects/page/' . self::FIRST, '{"title": "c"}', caller: 'anna');

        // THEN
        self::assertSame(['changes' => [], 'last' => 'v1.3', 'more' => false], $now);
        self::assertSame([['update', self::FIRST, 2]], self::changes(self::json($this->send('GET', '/changes/page?after=v1.3'))));
        self::assertSame(['changes' => [], 'last' => '0', 'more' => false], self::json($this->send('GET', '/changes/note?after=latest')));
    }

    public function testANumberFromBeforeIsTakenForTheVersionOfNow(): void
    {
        self::assertSame(['changes' => [], 'last' => 'v1.3', 'more' => false], self::json($this->send('GET', '/changes/page?after=3')));
    }

    public function testAReaderBeginsAgainAfterAMigration(): void
    {
        // GIVEN
        $last = $this->last();
        $fields = '[{"name": "name", "kind": "text", "classification": "public", "description": "A name."}]';

        // WHEN
        $this->send('POST', '/types/page/migrations', \sprintf('{"definition": {"name": "page", "description": "A page.", "fields": %s}, "steps": [{"rename": {"from": "title", "to": "name"}}], "dry_run": false}', $fields));
        $meanwhile = $this->last();
        $this->command('app:migrations:run');

        // THEN
        self::assertSame(['v1.3', 'v1.3', 'v2.3'], [$last, $meanwhile, $this->last()]);
        self::assertProblem(409, self::beginAgain('other_version'), $this->send('GET', '/changes/page?after=' . $last));
        self::assertSame('v2.3', self::json($this->send('GET', '/changes/page?after=0'))['last']);
    }

    public function testAReaderBeginsAgainAfterTheStoreWasBroughtBack(): void
    {
        // GIVEN
        $before = $this->last();

        // WHEN
        $this->command('app:changes:restart');
        $marked = $this->last();
        $this->command('app:changes:restart');

        // THEN
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}\.v1\.3$/D', $marked);
        self::assertNotSame($marked, $this->last());

        foreach ([$before, '3', $marked] as $after) {
            self::assertProblem(409, self::beginAgain('other_store'), $this->send('GET', '/changes/page?after=' . $after));
        }

        self::assertCount(3, self::changes(self::json($this->send('GET', '/changes/page?after=0'))));
        self::assertSame([], self::changes(self::json($this->send('GET', '/changes/page?after=' . $this->last()))));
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
        yield 'a number the type has not reached' => ['/changes/page?after=4', 409, self::beginAgain('not_reached')];
        yield 'a number in a type without changes' => ['/changes/note?after=v1.1', 409, self::beginAgain('not_reached')];
        yield 'the highest number there is' => ['/changes/page?after=v1.9999999999999999999', 409, self::beginAgain('not_reached')];
        yield 'a version the type is not in' => ['/changes/page?after=v2.1', 409, self::beginAgain('other_version')];
        yield 'the mark of another store' => ['/changes/page?after=0123abcd.v1.1', 409, self::beginAgain('other_store')];
        yield 'the end of a type that is not there' => ['/changes/other?after=latest', 404, []];
        yield 'nothing' => ['/changes/page?after=', 400, [['parameter' => 'after', 'code' => 'query.not_valid']]];
        yield 'a mark without a version' => ['/changes/page?after=0123abcd.1', 400, [['parameter' => 'after', 'code' => 'query.not_valid']]];
        yield 'no number' => ['/changes/page?after=03', 400, [['parameter' => 'after', 'code' => 'query.not_valid']]];
        yield 'a type that is not there' => ['/changes/other', 404, []];
        yield 'numbers out of their range' => ['/changes/page?after=-1&limit=101', 400, [['parameter' => 'after', 'code' => 'query.not_valid'], ['parameter' => 'limit', 'code' => 'query.not_valid']]];
    }

    /** @return list<array{parameter: string, code: string}> */
    private static function beginAgain(string $why): array
    {
        return [['parameter' => 'after', 'code' => 'changes.' . $why]];
    }

    private function last(): string
    {
        $last = self::json($this->send('GET', '/changes/page?after=latest'))['last'];
        self::assertIsString($last);

        return $last;
    }

    private function command(string $command): void
    {
        self::assertSame(0, new CommandTester(new Application(self::$kernel ?? self::fail('There is no kernel.'))->find($command))->execute([]));
    }

    /**
     * @param array<mixed> $answer
     *
     * @return list<list<mixed>>
     */
    private static function changes(array $answer): array
    {
        self::assertIsArray($answer['changes']);

        return array_map(static function (mixed $change): array {
            self::assertIsArray($change);
            self::assertIsString($change['at']);
            self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $change['at']);

            return [$change['operation'], $change['id'], $change['revision']];
        }, array_values($answer['changes']));
    }
}
