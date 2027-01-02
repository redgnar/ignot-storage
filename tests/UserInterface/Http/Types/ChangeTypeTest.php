<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Types;

use App\Application\Types\Exception\DefinitionLockTaken;
use App\Application\Types\Port\DefinitionLock;
use App\Tests\UserInterface\Http\ApiTestCase;
use App\UserInterface\Http\Types\TypeDefinitionResolver;
use PHPUnit\Framework\Attributes\DataProvider;

final class ChangeTypeTest extends ApiTestCase
{
    private const string OBJECT = '/objects/contract/0195c1a2-7b3e-7f10-9c44-000000000001';

    public function testATypeGetsAnotherDefinition(): void
    {
        // GIVEN
        $this->send('POST', '/types', self::definition());
        $new = self::definition(['description' => 'Other.', 'max_length' => 200], self::field('size', ['kind' => 'integer']));

        // WHEN
        $changed = $this->send('PUT', '/types/contract', $new);
        $again = $this->send('PUT', '/types/contract', $new);

        // THEN
        self::assertSame([204, '', 204], [$changed->getStatusCode(), $changed->getContent(), $again->getStatusCode()]);
        self::assertEquals(['version' => '1.1', 'definition' => json_decode($new, true)], self::json($this->send('GET', '/types/contract')));
    }

    public function testAFieldIsSaidToGoAwayAndNothingElseChanges(): void
    {
        // GIVEN
        $this->send('POST', '/types', self::definition());
        $this->send('PUT', self::OBJECT, '{"title":"old"}', caller: 'jan');
        $before = $this->send('GET', self::OBJECT)->getContent();
        $new = self::definition(['deprecated' => 'Use headline.']);

        // WHEN
        $changed = $this->send('PUT', '/types/contract', $new);

        // THEN
        self::assertSame(204, $changed->getStatusCode());
        self::assertEquals(['version' => '1.1', 'definition' => json_decode($new, true)], self::json($this->send('GET', '/types/contract')));
        self::assertStringContainsString('"description":"A field. Deprecated: Use headline.","deprecated":true', (string) $this->send('GET', '/types/contract/schema')->getContent());
        self::assertSame($before, $this->send('GET', self::OBJECT)->getContent());
        self::assertSame(204, $this->send('PUT', self::OBJECT, '{"title":"new"}', caller: 'jan')->getStatusCode());
    }

    public function testWhatWasWrittenBeforeShowsNewFieldsWithoutAValue(): void
    {
        // GIVEN
        $this->send('POST', '/types', self::definition());
        $this->send('PUT', self::OBJECT, '{"title":"old"}', caller: 'jan');
        $new = self::definition([], self::field('size', ['kind' => 'integer', 'filterable' => true]), self::field('place', ['kind' => 'structure', 'fields' => [self::field('city', ['kind' => 'text'])]]), self::field('tags', ['kind' => 'list', 'of' => ['kind' => 'integer']]));

        // WHEN
        $this->send('PUT', '/types/contract', $new);
        $before = array_map(fn(string $uri): mixed => self::json($this->send('GET', $uri))['content'] ?? null, [self::OBJECT, self::OBJECT . '/revisions/1']);
        $written = $this->send('PUT', self::OBJECT, '{"title":"new","size":3,"place":{"city":"Lublin"},"tags":[1]}', caller: 'jan');
        $revisions = array_map(fn(int $number): mixed => self::json($this->send('GET', self::OBJECT . '/revisions/' . $number))['content'] ?? null, [1, 2]);

        // THEN
        $empty = ['title' => 'old', 'size' => null, 'place' => null, 'tags' => []];
        self::assertSame([$empty, $empty], $before);
        self::assertSame(204, $written->getStatusCode());
        self::assertSame([$empty, ['title' => 'new', 'size' => 3, 'place' => ['city' => 'Lublin'], 'tags' => [1]]], $revisions);
        self::assertCount(1, (array) (self::json($this->send('GET', '/objects/contract?filter=size%20%3D%3D%203'))['objects'] ?? []));
    }

    /** @param list<array{pointer: string, code: string}> $findings */
    #[DataProvider('refused')]
    public function testAChangeThatIsRefusedChangesNothing(string $path, string $body, string $type, int $status, array $findings): void
    {
        // GIVEN
        $this->send('POST', '/types', self::definition());
        $before = $this->send('GET', '/types/contract')->getContent();

        // WHEN
        $response = $this->send('PUT', $path, $body, $type);

        // THEN
        self::assertProblem($status, $findings, $response);
        self::assertSame($before, $this->send('GET', '/types/contract')->getContent());
    }

    /** @return iterable<string, array{string, string, string, int, list<array{pointer: string, code: string}>}> */
    public static function refused(): iterable
    {
        [$path, $json] = ['/types/contract', 'application/json'];

        yield 'what needs a migration, each at its place' => [$path, self::definition(['max_length' => 50, 'required' => true], self::field('size', ['kind' => 'integer', 'required' => true])), $json, 409, [
            ['pointer' => '/fields/0/required', 'code' => 'definition.needs_migration'],
            ['pointer' => '/fields/0/max_length', 'code' => 'definition.needs_migration'],
            ['pointer' => '/fields/1/required', 'code' => 'definition.needs_migration'],
        ]];
        yield 'another kind beside what is allowed' => [$path, self::definition(['kind' => 'choice', 'options' => ['a'], 'max_length' => null, 'description' => 'Other.']), $json, 409, [['pointer' => '/fields/0/kind', 'code' => 'definition.needs_migration']]];
        yield 'a target that is not there' => [$path, self::definition([], self::field('unit', ['kind' => 'reference', 'to' => 'unit'])), $json, 422, [['pointer' => '/fields/1/to', 'code' => 'definition.unknown_type']]];
        yield 'another name' => [$path, str_replace('"contract"', '"book"', self::definition()), $json, 422, [['pointer' => '/name', 'code' => 'definition.other_name']]];
        yield 'too much to filter by' => [$path, self::definition([], ...array_map(static fn(int $number): array => self::field('n' . $number, ['kind' => 'integer', 'filterable' => true]), range(1, 33))), $json, 422, [['pointer' => '/fields/33/filterable', 'code' => 'definition.too_many_filterable']]];
        yield 'an unknown type' => ['/types/nothing', str_replace('"contract"', '"nothing"', self::definition()), $json, 404, []];
        yield 'no definition' => [$path, '{"name":"contract"}', $json, 422, [['pointer' => '/description', 'code' => 'schema.required'], ['pointer' => '/fields', 'code' => 'schema.required']]];
        yield 'no JSON' => [$path, '{', $json, 400, [['pointer' => '', 'code' => 'source.malformed_json']]];
        yield 'another media type' => [$path, self::definition(), 'text/plain', 415, []];
        yield 'too much' => [$path, str_pad(self::definition(), TypeDefinitionResolver::MAX_BYTES + 1), $json, 413, []];
    }

    public function testATakenLockAsksToTryAgain(): void
    {
        // GIVEN
        self::getContainer()->set(DefinitionLock::class, new class implements DefinitionLock {
            public function hold(callable $work): void
            {
                $work();
            }

            public function holdForLong(callable $work): void
            {
                throw new DefinitionLockTaken();
            }
        });
        $this->send('POST', '/types', self::definition());

        // WHEN
        $response = $this->send('PUT', '/types/contract', self::definition(['description' => 'Other.']));

        // THEN
        self::assertProblem(503, [], $response);
        self::assertSame('5', $response->headers->get('Retry-After'));
    }

    /**
     * @param array<string, mixed> $title what is different about the first field
     * @param array<string, mixed> ...$more
     */
    private static function definition(array $title = [], array ...$more): string
    {
        $first = array_filter($title + self::field('title', ['kind' => 'text', 'max_length' => 100]), static fn(mixed $value): bool => $value !== null);

        return json_encode(['name' => 'contract', 'description' => 'A contract.', 'versioned' => true, 'fields' => [$first, ...array_values($more)]], \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $field
     *
     * @return array<string, mixed>
     */
    private static function field(string $name, array $field): array
    {
        return ['name' => $name, 'classification' => 'public', 'description' => 'A field.'] + $field;
    }
}
