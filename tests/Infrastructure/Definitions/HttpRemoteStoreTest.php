<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Definitions;

use App\Application\Definitions\Apply\DifferenceText;
use App\Application\Definitions\Apply\DifferenceTexts;
use App\Application\Definitions\Apply\ProfileToSave;
use App\Application\Definitions\Apply\TypeToChange;
use App\Application\Definitions\Apply\TypeToDefine;
use App\Application\Definitions\DefinitionFinding;
use App\Application\Definitions\DefinitionJson;
use App\Application\Definitions\DefinitionKind;
use App\Application\Definitions\DefinitionPath;
use App\Application\Definitions\DefinitionsCursor;
use App\Application\Definitions\Exception\StoreHasChanged;
use App\Application\Definitions\Exception\StoreNotReached;
use App\Application\Definitions\Exception\StoreRefused;
use App\Application\Definitions\ProfileNames;
use App\Application\Definitions\SentFile;
use App\Application\Definitions\SentFiles;
use App\Application\Definitions\StoreAddress;
use App\Domain\Access\ProfileName;
use App\Domain\Objects\ExpectedRevision;
use App\Domain\Types\ExpectedVersion;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeNames;
use App\Infrastructure\Definitions\HttpRemoteStore;
use Ingot\Error\MappingError;
use Ingot\JsonPointer;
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

    public function testAPlanIsAskedForWithTheFilesAsTheyAre(): void
    {
        // GIVEN
        $asked = '';
        $answer = '{"steps":[{"do":"define","type":"work"},{"do":"change","type":"unit","version":"1.3","differences":["a","b"],"profiles":["staff"],"definition":{"min":1.0}},{"do":"save","profile":"staff","revision":0}],'
            . '"lookups":{"kept":["unit"],"lost":["work"]},"only_in_the_store":{"types":["payroll"],"profiles":["old"]},"findings":[{"file":"types/a/b.json","pointer":"/a~1b","code":"c","message":"M."}]}';
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$asked, $answer): MockResponse {
            $asked = [$method, $url, $options['body'], ((array) $options['normalized_headers'])['content-type']];

            return new MockResponse($answer);
        });
        $file = static fn(TypeName|ProfileName $name, string $text): SentFile => new SentFile(DefinitionPath::of($name), new DefinitionJson($text));
        [$unit, $work, $staff] = [new TypeName('unit'), new TypeName('work'), new ProfileName('staff')];

        // WHEN
        $plan = new HttpRemoteStore($http, new StoreAddress('https://store'), '')->plan(new SentFiles($file($unit, ' { "a": 1, "a": 2 }'), $file($work, '{"w":1}'), new SentFile(new DefinitionPath(DefinitionKind::Type, 'a"b'), new DefinitionJson('} {')), $file($staff, '{"s":1}')));

        // THEN
        self::assertSame(['POST', 'https://store/definitions/plan', '{"types":{"unit": { "a": 1, "a": 2 },"work":{"w":1},"a\"b":null},"profiles":{"staff":{"s":1}}}', ['Content-Type: application/json']], $asked);
        self::assertEquals([
            new TypeToDefine($work, new DefinitionJson('{"w":1}')),
            new TypeToChange($unit, ExpectedVersion::parse('1.3'), new DifferenceTexts(new DifferenceText('a'), new DifferenceText('b')), new ProfileNames($staff), new DefinitionJson('{"min":1.0}')),
            new ProfileToSave($staff, new ExpectedRevision(0), new DefinitionJson('{"s":1}')),
        ], iterator_to_array($plan->steps));
        self::assertEquals([new TypeNames($unit), new TypeNames($work), new TypeNames(new TypeName('payroll')), new ProfileNames(new ProfileName('old'))], [$plan->keptLookups, $plan->lostLookups, $plan->onlyTypes, $plan->onlyProfiles]);
        self::assertEquals([new DefinitionFinding(new DefinitionPath(DefinitionKind::Type, 'a/b'), new MappingError(JsonPointer::fromString('/a~1b'), 'c', 'M.', null))], iterator_to_array($plan->findings));
    }

    #[TestWith(['{"do":"merge","type":"unit"}'])]
    #[TestWith(['{"do":"define","type":"nobody_sent_it"}'])]
    #[TestWith(['{"do":"change","type":"unit","version":"1","differences":[],"profiles":[]}'])]
    #[TestWith(['{"do":"change","type":"unit","version":"1.0","differences":[1],"profiles":[]}'])]
    #[TestWith(['{"do":"save","profile":"staff","revision":-1}'])]
    public function testAStepNobodyKnowsRefusesThePlan(string $step): void
    {
        // GIVEN
        $answer = \sprintf('{"steps":[%s],"lookups":{"kept":[],"lost":[]},"only_in_the_store":{"types":[],"profiles":[]},"findings":[]}', $step);
        $files = new SentFiles(new SentFile(DefinitionPath::of(new TypeName('unit')), new DefinitionJson('{}')), new SentFile(DefinitionPath::of(new ProfileName('staff')), new DefinitionJson('{}')));

        // THEN
        $this->expectException(StoreRefused::class);

        // WHEN
        new HttpRemoteStore(new MockHttpClient(new MockResponse($answer)), new StoreAddress('https://store'), '')->plan($files);
    }

    public function testEachStepIsSentWithWhatThePlanWasMadeFor(): void
    {
        // GIVEN
        $asked = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$asked): MockResponse {
            $headers = (array) $options['normalized_headers'];
            $asked[] = [$method, $url, $options['body'], $headers['expected-version'] ?? $headers['expected-revision'] ?? [], $headers['application-key']];

            return new MockResponse('', ['http_code' => \count($asked) === 4 ? 412 : 204]);
        });
        $store = new HttpRemoteStore($http, new StoreAddress('https://store'), 'k');

        // WHEN
        $store->define(new TypeName('unit'), new DefinitionJson('1'));
        $store->change(new TypeName('unit'), new DefinitionJson('2'), ExpectedVersion::parse('1.0'));
        $store->save(new ProfileName('staff'), new DefinitionJson('3'), new ExpectedRevision(4));

        // THEN
        self::assertSame([
            ['POST', 'https://store/types', '1', [], ['Application-Key: k']],
            ['PUT', 'https://store/types/unit', '2', ['Expected-Version: 1.0'], ['Application-Key: k']],
            ['PUT', 'https://store/profiles/staff', '3', ['Expected-Revision: 4'], ['Application-Key: k']],
        ], $asked);
        $this->expectException(StoreHasChanged::class);
        $store->save(new ProfileName('staff'), new DefinitionJson('3'), new ExpectedRevision(4));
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
