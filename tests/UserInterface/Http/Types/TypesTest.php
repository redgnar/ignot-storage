<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Types;

use App\Application\Types\Exception\DefinitionLockTaken;
use App\Application\Types\Port\DefinitionLock;
use App\Application\Types\SentLookups;
use App\Tests\UserInterface\Http\ApiTestCase;
use App\UserInterface\Http\Types\TypeDefinitionResolver;
use PHPUnit\Framework\Attributes\DataProvider;

final class TypesTest extends ApiTestCase
{
    public function testADefinedTypeIsReadWhereTheAnswerPoints(): void
    {
        // WHEN
        $defined = $this->send('POST', '/types', self::definition('order'));
        $read = $this->send('GET', (string) $defined->headers->get('Location'));

        // THEN
        self::assertSame(201, $defined->getStatusCode());
        self::assertSame('/types/order', $defined->headers->get('Location'));
        self::assertSame('{"name":"order"}', $defined->getContent());
        self::assertSame(['version' => '1.0', 'definition' => json_decode(self::definition('order'), true)], self::json($read));
    }

    public function testTheSameDefinitionGetsTheSameAnswer(): void
    {
        // GIVEN
        $first = $this->send('POST', '/types', self::definition('order'));

        // WHEN
        $second = $this->send('POST', '/types', self::definition('order'));

        // THEN
        self::assertSame([$first->getStatusCode(), $first->getContent()], [$second->getStatusCode(), $second->getContent()]);
    }

    public function testATakenNameIsAConflict(): void
    {
        // GIVEN
        $this->send('POST', '/types', self::definition('order'));

        // WHEN
        $response = $this->send('POST', '/types', self::definition('order', 'Something else.'));

        // THEN
        self::assertProblem(409, [], $response);
    }

    public function testEveryFindingIsAtItsPointer(): void
    {
        // WHEN
        $response = $this->send('POST', '/types', '{"name":"Order","description":"An order.","fields":[{"name":"a","kind":"map"}]}');

        // THEN
        self::assertProblem(422, [
            ['pointer' => '/name', 'code' => 'schema.pattern'],
            ['pointer' => '/fields/0/kind', 'code' => 'definition.unknown_kind'],
            ['pointer' => '/fields/0/classification', 'code' => 'schema.required'],
            ['pointer' => '/fields/0/description', 'code' => 'schema.required'],
        ], $response);
    }

    public function testABodyThatIsNotJsonIsMalformed(): void
    {
        // WHEN
        $response = $this->send('POST', '/types', '{');

        // THEN
        self::assertProblem(400, [['pointer' => '', 'code' => 'source.malformed_json']], $response);
    }

    public function testABodyOfAnotherMediaTypeIsRefused(): void
    {
        // WHEN
        $response = $this->send('POST', '/types', self::definition('order'), 'text/plain');

        // THEN
        self::assertProblem(415, [], $response);
    }

    public function testADefinitionOverTheLimitIsRefused(): void
    {
        // GIVEN
        $largest = str_pad(self::definition('order'), TypeDefinitionResolver::MAX_BYTES);

        // WHEN
        $refused = $this->send('POST', '/types', $largest . ' ');
        $accepted = $this->send('POST', '/types', $largest);

        // THEN
        self::assertProblem(413, [], $refused);
        self::assertSame(201, $accepted->getStatusCode());
    }

    public function testATakenLockAsksToTryAgain(): void
    {
        // GIVEN
        self::getContainer()->set(DefinitionLock::class, new class implements DefinitionLock {
            public function hold(callable $work): void
            {
                throw new DefinitionLockTaken();
            }

            public function holdForLong(callable $work): void
            {
                $this->hold($work);
            }
        });

        // WHEN
        $response = $this->send('POST', '/types', self::definition('order'));

        // THEN
        self::assertProblem(503, [], $response);
        self::assertSame('5', $response->headers->get('Retry-After'));
    }

    public function testAFailureDoesNotSayWhatFailed(): void
    {
        // GIVEN
        self::getContainer()->set(DefinitionLock::class, new class implements DefinitionLock {
            public function hold(callable $work): void
            {
                throw new \RuntimeException('The password is wrong.');
            }

            public function holdForLong(callable $work): void
            {
                $this->hold($work);
            }
        });

        // WHEN
        $response = $this->send('POST', '/types', self::definition('order'));

        // THEN
        self::assertSame(500, $response->getStatusCode());
        self::assertSame('{"status":500,"title":"Internal Server Error","detail":"The service failed to answer."}', $response->getContent());
    }

    public function testLookupsAreChangedAsAWhole(): void
    {
        // GIVEN
        $this->send('POST', '/types', '{"name": "sale", "description": "A sale.", "fields": [{"name": "a", "kind": "integer", "classification": "public", "description": "A.", "filterable": true}, {"name": "b", "kind": "integer", "classification": "public", "description": "B.", "filterable": true}]}');
        $lookups = '{"lookups": [{"equal": ["a"], "sort": "b"}]}';

        // WHEN
        $changed = $this->send('PUT', '/types/sale/lookups', $lookups);
        $read = self::json($this->send('GET', '/types/sale'));

        // THEN
        self::assertSame([204, ''], [$changed->getStatusCode(), $changed->getContent()]);
        self::assertSame('1.0', $read['version']);
        self::assertSame(json_decode($lookups, true), array_intersect_key((array) $read['definition'], ['lookups' => true]));
    }

    public function testObjectsThatShareAValueAreInTheWayOfUniqueFields(): void
    {
        // GIVEN
        $type = '{"name": "sale", "description": "A sale.", "fields": [{"name": "number", "kind": "text", "max_length": 20, "classification": "public", "description": "A number.", "filterable": true}]%s}';
        $this->send('POST', '/types', \sprintf($type, ''));
        $ids = ['0195c1a2-7b3e-7f10-9c44-000000000001', '0195c1a2-7b3e-7f10-9c44-000000000002'];

        foreach ($ids as $id) {
            $this->send('PUT', '/objects/sale/' . $id, '{"number": "secret"}', caller: 'anna');
        }

        // WHEN
        $refused = $this->send('PUT', '/types/sale', \sprintf($type, ', "unique": [["number"]]'));
        $errors = (array) self::json($refused)['errors'];

        // THEN
        self::assertSame(409, $refused->getStatusCode());
        self::assertSame([['pointer' => '/unique/0', 'ids' => $ids, 'code' => 'definition.values_shared', 'message' => '2 objects have the same value in "number".']], $errors);

        // WHEN
        $this->send('DELETE', '/objects/sale/' . $ids[1], caller: 'anna');
        $changed = $this->send('PUT', '/types/sale', \sprintf($type, ', "unique": [["number"]]'));
        $taken = $this->send('PUT', '/objects/sale/0195c1a2-7b3e-7f10-9c44-000000000003', '{"number": "secret"}', caller: 'anna');

        // THEN
        self::assertSame([204, [['number']]], [$changed->getStatusCode(), ((array) self::json($this->send('GET', '/types/sale'))['definition'])['unique']]);
        self::assertSame(409, $taken->getStatusCode());
        self::assertSame([['pointer' => '/number', 'ids' => [$ids[0]], 'code' => 'object.value_taken', 'message' => \sprintf('The object "%s" has the same value in "number".', $ids[0])]], self::json($taken)['errors']);
        self::assertStringNotContainsString('secret', $refused->getContent() . $taken->getContent());
    }

    /** @param list<array{pointer: string, code: string}> $findings */
    #[DataProvider('refusedLookups')]
    public function testLookupsATypeCannotHaveAreRefused(string $path, string $body, string $type, int $status, array $findings): void
    {
        // GIVEN
        $this->send('POST', '/types', self::definition('order'));

        // WHEN
        $response = $this->send('PUT', $path, $body, $type);

        // THEN
        self::assertProblem($status, $findings, $response);
    }

    /** @return iterable<string, array{string, string, string, int, list<array{pointer: string, code: string}>}> */
    public static function refusedLookups(): iterable
    {
        [$path, $json] = ['/types/order/lookups', 'application/json'];

        yield 'an unknown type' => ['/types/nothing/lookups', '{"lookups": []}', $json, 404, []];
        yield 'an unknown field' => [$path, '{"lookups": [{"equal": ["x", "y"]}]}', $json, 422, [['pointer' => '/lookups/0/equal/0', 'code' => 'definition.no_lookup_field'], ['pointer' => '/lookups/0/equal/1', 'code' => 'definition.no_lookup_field']]];
        yield 'nothing' => [$path, '{}', $json, 422, [['pointer' => '/lookups', 'code' => 'schema.required']]];
        yield 'a list' => [$path, '[]', $json, 422, [['pointer' => '', 'code' => 'schema.type']]];
        yield 'more than lookups' => [$path, '{"lookups": [], "fields": []}', $json, 422, [['pointer' => '/fields', 'code' => 'schema.additionalProperties']]];
        yield 'a field that is a number' => [$path, '{"lookups": [{"equal": ["a", 1]}]}', $json, 422, [['pointer' => '/lookups/0/equal/1', 'code' => 'schema.type']]];
        yield 'no JSON' => [$path, '{', $json, 400, [['pointer' => '', 'code' => 'source.malformed_json']]];
        yield 'another media type' => [$path, '{"lookups": []}', 'text/plain', 415, []];
        yield 'too much' => [$path, str_repeat(' ', SentLookups::MAX_BYTES) . '{}', $json, 413, []];
    }

    #[DataProvider('unknownPaths')]
    public function testWhatIsNotThereIsNotFound(string $path): void
    {
        // WHEN
        $response = $this->send('GET', $path);

        // THEN
        self::assertProblem(404, [], $response);
    }

    /** @return iterable<string, array{string}> */
    public static function unknownPaths(): iterable
    {
        yield 'a type' => ['/types/order'];
        yield 'a name no type can have' => ['/types/%00'];
        yield 'a name too long for a type' => ['/types/' . str_repeat('a', 25)];
        yield 'a name with a version' => ['/types/order_v1'];
        yield 'a path' => ['/nothing'];
    }

    public function testAMethodThatIsNotAllowedSaysWhichAre(): void
    {
        // WHEN
        $response = $this->send('DELETE', '/types');

        // THEN
        self::assertProblem(405, [], $response);
        self::assertSame('POST, GET', $response->headers->get('Allow'));
    }

    public function testTypesAreFoundPageByPage(): void
    {
        // GIVEN
        foreach (['order', 'order_line', 'customer'] as $name) {
            $this->send('POST', '/types', self::definition($name, 'About ' . $name));
        }

        // WHEN
        $first = self::json($this->send('GET', '/types?search=About+ORDER&limit=1'));
        $second = self::json($this->send('GET', '/types?search=About+ORDER&limit=1&cursor=order'));

        // THEN
        self::assertSame(['types' => [['name' => 'order', 'description' => 'About order', 'version' => '1.0']], 'next' => 'order'], $first);
        self::assertSame(['types' => [['name' => 'order_line', 'description' => 'About order_line', 'version' => '1.0']], 'next' => null], $second);
    }

    public function testWithoutParametersItListsEveryType(): void
    {
        // WHEN
        $response = $this->send('GET', '/types');

        // THEN
        self::assertSame('{"types":[],"next":null}', $response->getContent());
    }

    public function testAParameterThatDoesNotExistIsRefused(): void
    {
        // WHEN
        $response = $this->send('GET', '/types?serach=a');

        // THEN
        self::assertProblem(400, [['parameter' => 'serach', 'code' => 'query.unknown_parameter']], $response);
    }

    public function testAParameterWhoseNameIsNotUtf8IsRefused(): void
    {
        // WHEN
        $response = $this->send('GET', '/types?%ff=a');

        // THEN
        self::assertProblem(400, [['parameter' => "\u{FFFD}", 'code' => 'query.unknown_parameter']], $response);
    }

    #[DataProvider('limits')]
    public function testItKeepsTheLimitsOfAQuery(string $query, ?string $parameter): void
    {
        // WHEN
        $response = $this->send('GET', '/types?' . $query);

        // THEN
        if ($parameter === null) {
            self::assertSame(200, $response->getStatusCode());
        } else {
            self::assertProblem(400, [['parameter' => $parameter, 'code' => 'query.not_valid']], $response);
        }
    }

    /** @return iterable<string, array{string, string|null}> */
    public static function limits(): iterable
    {
        yield 'the smallest page' => ['limit=1', null];
        yield 'the largest page' => ['limit=100', null];
        yield 'an empty page' => ['limit=0', 'limit'];
        yield 'a page too large' => ['limit=101', 'limit'];
        yield 'a limit that is not a number' => ['limit=ten', 'limit'];
        yield 'the longest search' => ['search=' . str_repeat('a', 200), null];
        yield 'a search too long' => ['search=' . str_repeat('a', 201), 'search'];
        yield 'a search with a NUL' => ['search=%00', 'search'];
        yield 'a search that is not UTF-8' => ['search=%ff', 'search'];
        yield 'a search that is a list' => ['search[]=a', 'search'];
        yield 'an empty cursor' => ['cursor=', null];
        yield 'the longest cursor' => ['cursor=' . str_repeat('a', 24), null];
        yield 'a cursor too long' => ['cursor=' . str_repeat('a', 25), 'cursor'];
        yield 'a cursor that is not a name' => ['cursor=%00', 'cursor'];
        yield 'a cursor no type can have as its name' => ['cursor=order_v1', 'cursor'];
    }

    private static function definition(string $name, string $description = 'An order.'): string
    {
        return json_encode(['name' => $name, 'description' => $description, 'fields' => [
            ['kind' => 'integer', 'name' => 'number', 'classification' => 'public', 'description' => 'Its number.', 'filterable' => true],
        ]], \JSON_THROW_ON_ERROR);
    }
}
