<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Objects;

use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Objects\ObjectDocument;
use App\Application\Objects\Port\WriteTransaction;
use App\Tests\UserInterface\Http\ApiTestCase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

final class WriteObjectTest extends ApiTestCase
{
    private const string ADDRESS = '/objects/order/0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11';

    protected function setUp(): void
    {
        parent::setUp();
        $this->send('POST', '/types', <<<'JSON'
            {"name": "order", "description": "An order.", "fields": [
                {"name": "number", "kind": "integer", "classification": "public", "description": "A number.", "required": true},
                {"name": "note", "kind": "text", "classification": "public", "description": "A note."}
            ]}
            JSON);
    }

    public function testANewObjectIsCreatedAtItsAddress(): void
    {
        // WHEN
        $response = $this->write('{"number": 1}', '/objects/order/0195C1A2-7B3E-7F10-9C44-2A6D5E8F0B11');

        // THEN
        self::assertSame(201, $response->getStatusCode());
        self::assertSame(self::ADDRESS, $response->headers->get('Location'));
        self::assertSame('{"id":"0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11"}', $response->getContent());
    }

    public function testAnObjectThatExistsIsAnsweredWithoutABody(): void
    {
        // GIVEN
        $this->write('{"number": 1}');

        // WHEN
        $same = $this->write('{"number": 1}');
        $changed = $this->write('{"number": 2}');

        // THEN
        self::assertSame([204, ''], [$same->getStatusCode(), $same->getContent()]);
        self::assertSame([204, ''], [$changed->getStatusCode(), $changed->getContent()]);
    }

    public function testEveryFindingIsAtItsPointer(): void
    {
        // WHEN
        $response = $this->write('{"note": 1, "total": 1}');

        // THEN
        self::assertProblem(422, [
            ['pointer' => '/number', 'code' => 'object.required'],
            ['pointer' => '/note', 'code' => 'mapping.type'],
            ['pointer' => '/total', 'code' => 'object.unknown_field'],
        ], $response);
    }

    public function testABodyThatIsNotJsonIsMalformed(): void
    {
        self::assertProblem(400, [['pointer' => '', 'code' => 'source.malformed_json']], $this->write(''));
    }

    public function testThePathAndTheHeadersAreJudgedTogether(): void
    {
        // WHEN
        $response = $this->send('PUT', '/objects/order/1', '{"number": 1}', headers: ['Keep-Revision' => 'maybe']);

        // THEN
        self::assertProblem(400, [
            ['parameter' => 'id', 'code' => 'path.not_valid'],
            ['header' => 'Caller-Identity', 'code' => 'header.not_valid'],
            ['header' => 'Keep-Revision', 'code' => 'header.not_valid'],
        ], $response);
    }

    public function testAWriteCanExpectTheRevisionItSaw(): void
    {
        // WHEN
        $created = $this->write('{"number": 1}', headers: ['Expected-Revision' => '0']);
        $changed = $this->write('{"number": 2}', headers: ['Expected-Revision' => '1']);
        $repeated = $this->write('{"number": 2}', headers: ['Expected-Revision' => '1']);
        $late = $this->write('{"number": 3}', headers: ['Expected-Revision' => '1']);

        // THEN
        self::assertSame([201, '1'], [$created->getStatusCode(), $created->headers->get('Object-Revision')]);
        self::assertSame([204, '2'], [$changed->getStatusCode(), $changed->headers->get('Object-Revision')]);
        self::assertSame([204, '2'], [$repeated->getStatusCode(), $repeated->headers->get('Object-Revision')]);
        self::assertProblem(412, [], $late);
    }

    public function testAnObjectThatIsNotThereIsAtNoRevision(): void
    {
        // WHEN
        $refused = $this->write('{"number": 1}', headers: ['Expected-Revision' => '1']);

        // THEN
        self::assertProblem(412, [], $refused);
        self::assertSame(404, $this->send('GET', self::ADDRESS)->getStatusCode());
    }

    #[DataProvider('expectations')]
    public function testAnExpectationThatIsNoRevisionIsRefused(string $expected): void
    {
        self::assertProblem(400, [['header' => 'Expected-Revision', 'code' => 'header.not_valid']], $this->write('{"number": 1}', headers: ['Expected-Revision' => $expected]));
    }

    /** @return iterable<string, array{string}> */
    public static function expectations(): iterable
    {
        yield 'nothing' => [''];
        yield 'a word' => ['last'];
        yield 'below 0' => ['-1'];
        yield 'over the limit' => ['2147483648'];
    }

    public function testAWriteSaysWhetherItsRevisionIsKept(): void
    {
        // GIVEN
        $this->send('POST', '/types', '{"name": "page", "description": "A page.", "versioned": true, "fields": [{"name": "number", "kind": "integer", "classification": "public", "description": "A number."}]}');
        $address = '/objects/page/0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11';

        // WHEN
        $statuses = [
            $this->write('{"number": 1}', $address)->getStatusCode(),
            $this->write('{"number": 2}', $address, ['Keep-Revision' => 'false'])->getStatusCode(),
            $this->write('{"number": 3}', $address, ['Keep-Revision' => 'true'])->getStatusCode(),
        ];

        // THEN
        self::assertSame([201, 204, 204], $statuses);
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        self::assertSame([1, 3], $connection->fetchFirstColumn('SELECT rev FROM data_page_revisions ORDER BY rev'));
    }

    public function testATypeThatIsNotVersionedCannotKeepARevision(): void
    {
        self::assertProblem(409, [], $this->write('{"number": 1}', headers: ['Keep-Revision' => 'true']));
        self::assertSame(201, $this->write('{"number": 1}', headers: ['Keep-Revision' => 'false'])->getStatusCode());
    }

    public function testAnotherWordForKeepingARevisionIsRefused(): void
    {
        self::assertProblem(400, [['header' => 'Keep-Revision', 'code' => 'header.not_valid']], $this->write('{"number": 1}', headers: ['Keep-Revision' => 'no']));
    }

    public function testABodyOfAnotherMediaTypeIsRefused(): void
    {
        self::assertProblem(415, [], $this->send('PUT', self::ADDRESS, '{"number": 1}', 'text/plain', 'anna'));
    }

    public function testABodyOverTheLimitIsRefused(): void
    {
        // GIVEN
        $largest = str_pad('{"number": 1}', ObjectDocument::MAX_BYTES);

        // WHEN
        $accepted = $this->write($largest);
        $refused = $this->write($largest . ' ');

        // THEN
        self::assertSame(201, $accepted->getStatusCode());
        self::assertProblem(413, [], $refused);
    }

    #[DataProvider('unknownTypes')]
    public function testATypeThatIsNotThereHasNoObjects(string $type): void
    {
        self::assertProblem(404, [], $this->write('{}', \sprintf('/objects/%s/0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11', $type)));
    }

    /** @return iterable<string, array{string}> */
    public static function unknownTypes(): iterable
    {
        yield 'not defined' => ['customer'];
        yield 'a name no type can have' => ['order_v1'];
    }

    public function testAnInterruptedWriteAsksToTryAgain(): void
    {
        // GIVEN
        self::getContainer()->set(WriteTransaction::class, new class implements WriteTransaction {
            public function run(callable $work): mixed
            {
                throw new WriteInterrupted(new \RuntimeException());
            }
        });

        // WHEN
        $response = $this->write('{"number": 1}');

        // THEN
        self::assertProblem(503, [], $response);
        self::assertSame('5', $response->headers->get('Retry-After'));
    }

    public function testAnInterruptedRestoreAsksToTryAgain(): void
    {
        // GIVEN
        self::getContainer()->set(WriteTransaction::class, new class implements WriteTransaction {
            public function run(callable $work): mixed
            {
                throw new WriteInterrupted(new \RuntimeException());
            }
        });
        $this->send('POST', '/types', '{"name": "page", "description": "A page.", "versioned": true, "fields": [{"name": "number", "kind": "integer", "classification": "public", "description": "A number."}]}');

        // WHEN
        $response = $this->send('POST', '/objects/page/0195c1a2-7b3e-7f10-9c44-000000000001/revisions/1/restore', caller: 'anna');

        // THEN
        self::assertProblem(503, [], $response);
    }

    /** @param array<string, string> $headers */
    private function write(string $body, string $uri = self::ADDRESS, array $headers = []): Response
    {
        return $this->send('PUT', $uri, $body, caller: 'anna', headers: $headers);
    }
}
