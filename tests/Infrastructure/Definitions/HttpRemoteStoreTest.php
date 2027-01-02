<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Definitions;

use App\Application\Definitions\DefinitionsCursor;
use App\Application\Definitions\Exception\StoreNotReached;
use App\Application\Definitions\Exception\StoreRefused;
use App\Application\Definitions\StoreAddress;
use App\Infrastructure\Definitions\HttpRemoteStore;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class HttpRemoteStoreTest extends TestCase
{
    private const string TYPE = '{"name":"%s","version":"2.1","definition":{"name":"%1$s","empty":{},"min":1.0}}';

    public function testItFollowsThePagesToTheEnd(): void
    {
        // GIVEN
        $asked = [];
        $pages = [
            \sprintf('{"types":[%s],"profiles":[],"next":"types/unit"}', \sprintf(self::TYPE, 'unit')),
            \sprintf('{"types":[%s],"profiles":[{"name":"staff","revision":4,"profile":{"description":"Ä/b"}}],"next":null}', \sprintf(self::TYPE, 'work')),
        ];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$asked, $pages): MockResponse {
            $asked[] = [$method, $url, ((array) $options['normalized_headers'])['application-key'] ?? null];

            return new MockResponse($pages[\count($asked) - 1]);
        });

        // WHEN
        $found = iterator_to_array(new HttpRemoteStore($http, new StoreAddress('https://store'), 'the key')->definitions(), false);

        // THEN
        self::assertSame([
            ['GET', 'https://store/definitions?limit=100', ['Application-Key: the key']],
            ['GET', 'https://store/definitions?limit=100&cursor=types%2Funit', ['Application-Key: the key']],
        ], $asked);
        self::assertSame(['types/unit', 'types/work', 'profiles/staff'], array_map(static fn($one): string => DefinitionsCursor::at($one)->toString(), $found));
        self::assertSame('{"name":"unit","empty":{},"min":1.0}', $found[0]->definition->text ?? null);
        self::assertSame('{"description":"Ä/b"}', $found[2]->profile->text ?? null);
    }

    #[TestWith([403, '{"title":"Forbidden","detail":"The key is missing."}', 'GET /definitions was refused with 403: The key is missing.'])]
    #[TestWith([400, '{"detail":"The query is not valid.","errors":[{"parameter":"limit","message":"Too many."},{"pointer":"/a","message":"Wrong."}]}', 'GET /definitions was refused with 400: The query is not valid. Too many. /a Wrong.'])]
    #[TestWith([404, '<html>', 'GET /definitions: the answer is not one'])]
    #[TestWith([302, '', 'GET /definitions: the answer is not one'])]
    #[TestWith([200, '<html>', 'GET /definitions: the answer is not one'])]
    #[TestWith([200, '{"types":[],"profiles":[]}', 'GET /definitions: the answer is not one'])]
    #[TestWith([200, '{"types":{},"profiles":[],"next":null}', 'GET /definitions: the answer is not one'])]
    #[TestWith([200, '{"types":[{"name":"Unit","version":"1.0","definition":{}}],"profiles":[],"next":null}', 'GET /definitions: the answer is not one'])]
    #[TestWith([200, '{"types":[{"name":"unit","version":"1","definition":{}}],"profiles":[],"next":null}', 'GET /definitions: the answer is not one'])]
    #[TestWith([200, '{"types":[{"name":"unit","version":"1.0","definition":[]}],"profiles":[],"next":null}', 'GET /definitions: the answer is not one'])]
    public function testAnyOtherAnswerIsARefusal(int $status, string $body, string $message): void
    {
        // GIVEN
        $store = new HttpRemoteStore(new MockHttpClient(new MockResponse($body, ['http_code' => $status, 'response_headers' => $status === 302 ? ['Location: https://elsewhere'] : []])), new StoreAddress('https://store'), '');

        // THEN
        try {
            iterator_to_array($store->definitions(), false);
            self::fail('It was taken for an answer.');
        } catch (StoreRefused $refusal) {
            self::assertSame(0, strpos($refusal->getMessage(), $message), $refusal->getMessage());
            self::assertSame($status, $refusal->status);
        }
    }

    public function testAStoreThatDoesNotAnswerIsNamed(): void
    {
        // GIVEN
        $store = new HttpRemoteStore(new MockHttpClient(new MockResponse('', ['error' => 'No route.'])), new StoreAddress('https://store'), '');

        // THEN
        $this->expectException(StoreNotReached::class);
        $this->expectExceptionMessage('The store at https://store does not answer: No route.');
        iterator_to_array($store->definitions(), false);
    }
}
