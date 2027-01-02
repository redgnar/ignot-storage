<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Access;

use App\Application\Access\Issuer\Exception\IssuerNotFound;
use App\Domain\Access\Issuer\IssuerName;
use App\Tests\TokenSigner;
use App\UserInterface\Http\Access\Issuer\IssuerDocumentResolver;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Response;

final class IssuersTest extends AccessApiTestCase
{
    private TokenSigner $signer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->signer = TokenSigner::es256();
        $this->send('PUT', '/profiles/unit_worker', self::PROFILE);
    }

    public function testASavedIssuerIsReadWhereTheAnswerPoints(): void
    {
        // WHEN
        $saved = $this->register($this->document());
        $read = $this->send('GET', (string) $saved->headers->get('Location'));

        // THEN
        self::assertSame([201, '/issuers/north', '{"name":"north"}', '1'], [$saved->getStatusCode(), $saved->headers->get('Location'), $saved->getContent(), $saved->headers->get('Object-Revision')]);
        self::assertSame([200, '1'], [$read->getStatusCode(), $read->headers->get('Object-Revision')]);
        self::assertEquals((array) json_decode($this->document(), true) + ['longest_life' => 900], self::json($read));
    }

    public function testAnIssuerIsReplacedByWhoHasSeenIt(): void
    {
        // GIVEN
        $this->register($this->document());

        // WHEN
        $answers = [
            $this->register($this->document(), ['Expected-Revision' => '9']),
            $this->register($this->document(['description' => 'B.']), ['Expected-Revision' => '1']),
            $this->register($this->document(['description' => 'C.']), ['Expected-Revision' => '1']),
        ];

        // THEN
        self::assertSame([[204, '1'], [204, '2'], [412, null]], array_map(static fn(Response $answer): array => [$answer->getStatusCode(), $answer->headers->get('Object-Revision')], $answers));
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        self::assertSame(['anna'], $connection->fetchFirstColumn('SELECT changed_by FROM issuers'));
    }

    public function testEveryFindingIsAtItsPointer(): void
    {
        self::assertProblem(422, [
            ['pointer' => '/keys/0/public_key', 'code' => 'issuer.key_not_valid'],
            ['pointer' => '/values/unit', 'code' => 'issuer.missing_value'],
        ], $this->register($this->document(['keys' => [['algorithm' => 'RS256'] + $this->signer->registered()], 'values' => new \stdClass()])));
        self::assertProblem(422, [['pointer' => '/algorithms', 'code' => 'schema.additionalProperties']], $this->register($this->document(['algorithms' => ['none']])));
        self::assertProblem(404, [], $this->send('GET', '/issuers/north'));
    }

    public function testAPrivateKeyIsNeitherKeptNorRepeated(): void
    {
        // GIVEN
        $private = $this->signer->privateKey();

        // WHEN
        $response = $this->register($this->document(['keys' => [['public_key' => $private] + $this->signer->registered()]]));

        // THEN
        self::assertProblem(422, [['pointer' => '/keys/0/public_key', 'code' => 'schema.pattern']], $response);
        self::assertStringNotContainsString(explode("\n", $private)[1], stripslashes((string) $response->getContent()));
        self::assertProblem(404, [], $this->send('GET', '/issuers/north'));
    }

    public function testAKeyOfAnotherKindIsAFinding(): void
    {
        // GIVEN
        $ed25519 = "-----BEGIN PUBLIC KEY-----\nMCowBQYDK2VwAyEAhGu/o2AofHkBnwg9EszUQ3oYH/r2hmaOaS1/FJPtGoc=\n-----END PUBLIC KEY-----\n";

        // WHEN
        $response = $this->register($this->document(['keys' => [['public_key' => $ed25519] + $this->signer->registered()]]));

        // THEN
        self::assertProblem(422, [['pointer' => '/keys/0/public_key', 'code' => 'issuer.key_not_valid']], $response);
    }

    public function testARequestThatCannotBeReadIsRefused(): void
    {
        // GIVEN
        $largest = str_pad($this->document(), IssuerDocumentResolver::MAX_BYTES);

        // THEN
        self::assertProblem(400, [['pointer' => '', 'code' => 'source.malformed_json']], $this->register('{'));
        self::assertProblem(413, [], $this->register($largest . ' '));
        self::assertProblem(415, [], $this->send('PUT', '/issuers/north', $largest, 'text/plain', 'anna'));
        self::assertProblem(400, [['header' => 'Caller-Identity', 'code' => 'header.not_valid'], ['header' => 'Expected-Revision', 'code' => 'header.not_valid']], $this->send('PUT', '/issuers/north', $largest, headers: ['Expected-Revision' => 'x']));
        self::assertSame(201, $this->register($largest)->getStatusCode());

        foreach (['PUT', 'GET', 'DELETE'] as $method) {
            self::assertProblem(400, [['parameter' => 'name', 'code' => 'path.not_valid']], $this->send($method, '/issuers/north:south', $this->document(), caller: 'anna'));
        }
    }

    public function testADeletedIssuerIsGone(): void
    {
        // GIVEN
        $this->register($this->document());

        // WHEN
        $answers = [
            $this->send('DELETE', '/issuers/north'),
            $this->send('DELETE', '/issuers/north', caller: 'anna', headers: ['Expected-Revision' => '2']),
            $this->send('DELETE', '/issuers/north', caller: 'anna', headers: ['Expected-Revision' => '1']),
            $this->send('DELETE', '/issuers/north', caller: 'anna'),
        ];

        // THEN
        self::assertSame([400, 412, 204, 404], array_map(static fn(Response $answer): int => $answer->getStatusCode(), $answers));
        self::assertSame(IssuerNotFound::named(new IssuerName('north'))->getMessage(), self::json($answers[3])['detail']);
    }

    /** @param array<string, string> $headers */
    private function register(string $document, array $headers = []): Response
    {
        return $this->send('PUT', '/issuers/north', $document, caller: 'anna', headers: $headers);
    }

    /** @param array<string, mixed> $members */
    private function document(array $members = []): string
    {
        return json_encode($members + [
            'description' => 'Signs its own.',
            'issuer' => 'https://login.north.example',
            'audience' => 'https://store.example.org',
            'keys' => [$this->signer->registered()],
            'profiles' => ['unit_worker'],
            'values' => ['unit' => ['claim' => 'unit_id']],
            'actor_claim' => 'sub',
        ], \JSON_THROW_ON_ERROR);
    }
}
