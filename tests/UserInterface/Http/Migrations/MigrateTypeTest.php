<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Migrations;

use App\Domain\Migrations\Document\MigrationDocuments;
use App\Tests\UserInterface\Http\ApiTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class MigrateTypeTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->send('POST', '/types', self::encoded(self::definition([self::field('phone'), self::field('size'), self::field('legacy_code')])));
    }

    public function testADryRunSaysWhatWouldBecomeOfTheObjects(): void
    {
        // GIVEN
        foreach (['{"phone":"1","size":"12","legacy_code":"x"}', '{"phone":"2","size":"large"}', '{"size":"7"}'] as $index => $object) {
            $this->send('PUT', self::object($index + 1), $object, caller: 'anna');
        }

        $before = array_map(fn(string $uri): string => (string) $this->send('GET', $uri)->getContent(), ['/types/contract', self::object(1), self::object(2), '/objects/contract/changes']);

        // WHEN
        $response = $this->send('POST', '/types/contract/migrations', self::encoded([
            'definition' => self::definition([self::field('phone_number', ['required' => true]), self::field('size', ['kind' => 'integer'])]),
            'steps' => [
                ['rename' => ['from' => 'phone', 'to' => 'phone_number']],
                ['cast' => ['field' => 'phone_number']],
                ['cast' => ['field' => 'size', 'on_error' => 'null']],
                ['remove' => ['field' => 'legacy_code']],
            ],
            'dry_run' => true,
        ]));

        // THEN
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame([
            'looked_at' => 3,
            'more' => false,
            'passed' => 2,
            'failed' => 1,
            'emptied' => [['field' => 'size', 'objects' => 1]],
            'findings' => [['field' => 'phone_number', 'code' => 'object.required', 'objects' => 1]],
            'failed_objects' => [['id' => substr(self::object(3), -36), 'errors' => [['pointer' => '/phone_number', 'code' => 'object.required', 'message' => 'The field has to have a value.']]]],
            'profiles' => [],
        ], self::json($response));
        self::assertSame($before, array_map(fn(string $uri): string => (string) $this->send('GET', $uri)->getContent(), ['/types/contract', self::object(1), self::object(2), '/objects/contract/changes']));
    }

    public function testAMaskThatLeavesSomethingElseOfAFieldOfAnotherKindIsNamed(): void
    {
        // GIVEN
        $fields = static fn(string $kind): array => ['name' => 'book'] + self::definition([self::field('published_on', ['kind' => $kind]), self::field('pages', ['kind' => $kind === 'date' ? 'integer' : 'text'])]);
        $this->send('POST', '/types', self::encoded($fields('date')));
        $this->send('PUT', '/profiles/clerk', '{"description":"A.","types":{"book":{"classifications":{"public":"mask","internal":"mask"}}}}');

        // WHEN
        $response = $this->send('POST', '/types/book/migrations', self::encoded(['definition' => $fields('text'), 'steps' => [['cast' => ['field' => 'published_on']], ['cast' => ['field' => 'pages']]], 'dry_run' => true]));

        // THEN
        self::assertSame([['name' => 'clerk', 'findings' => [], 'shows_more' => [
            ['field' => 'published_on', 'from' => 'mask', 'to' => 'mask', 'message' => 'It was masked except for its year, and is masked except for the end of its text now.'],
            ['field' => 'pages', 'from' => 'mask', 'to' => 'mask', 'message' => 'It was masked as a whole, and is masked except for the end of its text now.'],
        ], 'no_longer_writes' => []]], self::json($response)['profiles'] ?? $response->getContent());
    }

    public function testWhatIsWrongWithAnObjectAsAWholeHasNoField(): void
    {
        // GIVEN
        $this->send('POST', '/types', self::encoded(['name' => 'book'] + self::definition([self::field('rows', ['kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => [self::field('a'), self::field('b')]]])])));
        $this->send('PUT', '/objects/book/' . substr(self::object(1), -36), '{"rows":[{"a":"1"}]}', caller: 'anna');

        // WHEN
        $response = $this->send('POST', '/types/book/migrations', self::encoded([
            'definition' => ['name' => 'book'] + self::definition([self::field('rows', ['kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => [self::field('b')]]])]),
            'steps' => [['remove' => ['field' => 'rows.a']]],
            'dry_run' => true,
        ]));

        // THEN
        self::assertSame([['field' => 'rows', 'code' => 'object.empty_entry', 'objects' => 1]], self::json($response)['findings'] ?? null);
    }

    /**
     * @param array<string, mixed> $sent
     * @param list<array{pointer: string, code: string}> $findings
     */
    #[DataProvider('refused')]
    public function testWhatIsWrongIsSaidWhereItIs(array $sent, array $findings): void
    {
        self::assertProblem(422, $findings, $this->send('POST', '/types/contract/migrations', self::encoded($sent)));
        self::assertProblem(422, $findings, $this->send('POST', '/types/contract/migrations', self::encoded(['dry_run' => false] + $sent)));
        self::assertSame(['migrations' => []], self::json($this->send('GET', '/types/contract/migrations')));
    }

    /** @return iterable<string, array{array<string, mixed>, list<array{pointer: string, code: string}>}> */
    public static function refused(): iterable
    {
        $same = self::definition([self::field('phone'), self::field('size'), self::field('legacy_code')]);
        $less = self::definition([self::field('phone'), self::field('size')]);

        yield 'the shape' => [['definition' => $less, 'steps' => [['remove' => ['fields' => 'x']]], 'dry_run' => true], [['pointer' => '/steps/0/remove/field', 'code' => 'schema.required'], ['pointer' => '/steps/0/remove/fields', 'code' => 'schema.additionalProperties']]];
        yield 'a missing step' => [['definition' => $less, 'steps' => [], 'dry_run' => true], [['pointer' => '/definition/fields', 'code' => 'migration.step_missing']]];
        yield 'nothing to do' => [['definition' => $same, 'steps' => [], 'dry_run' => true], [['pointer' => '/definition', 'code' => 'migration.not_needed']]];
        yield 'another type' => [['definition' => ['name' => 'book'] + $same, 'steps' => [], 'dry_run' => true], [['pointer' => '/definition/name', 'code' => 'definition.other_name']]];
    }

    public function testTheRequestIsHeldToTheRulesOfEveryOther(): void
    {
        foreach ([true, false] as $dryRun) {
            self::assertProblem(404, [], $this->send('POST', '/types/book/migrations', self::encoded(['definition' => ['name' => 'book'] + self::definition([self::field('a')]), 'steps' => [], 'dry_run' => $dryRun])));
        }

        self::assertProblem(400, [['pointer' => '', 'code' => 'source.malformed_json']], $this->send('POST', '/types/contract/migrations', '{'));
        self::assertProblem(415, [], $this->send('POST', '/types/contract/migrations', '{}', 'text/plain'));
        self::assertProblem(413, [], $this->send('POST', '/types/contract/migrations', str_repeat(' ', MigrationDocuments::MAX_BYTES + 1)));
        self::assertProblem(400, [['pointer' => '', 'code' => 'source.malformed_json']], $this->send('POST', '/types/contract/migrations', str_repeat(' ', MigrationDocuments::MAX_BYTES)));
    }

    private static function object(int $number): string
    {
        return \sprintf('/objects/contract/0195c1a2-7b3e-7f10-9c44-%012d', $number);
    }

    /** @param array<string, mixed> $document */
    private static function encoded(array $document): string
    {
        return json_encode($document, \JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<array<string, mixed>> $fields
     *
     * @return array<string, mixed>
     */
    private static function definition(array $fields): array
    {
        return ['name' => 'contract', 'description' => 'A contract.', 'fields' => $fields];
    }

    /**
     * @param array<string, mixed> $members
     *
     * @return array<string, mixed>
     */
    private static function field(string $name, array $members = []): array
    {
        return $members + ['name' => $name, 'kind' => 'text', 'classification' => 'public', 'description' => 'A field.'];
    }
}
