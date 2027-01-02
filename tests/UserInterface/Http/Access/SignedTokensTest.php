<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Access;

use App\Domain\Access\Issuer\SignedTokenText;
use App\Tests\TokenSigner;
use App\Tests\UserInterface\Http\ApiTestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Log\Logger;

/** What whoever sends a signed token is told, and what whoever runs the store is. */
final class SignedTokensTest extends ApiTestCase
{
    private const string UNIT = '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11';

    private const string SECRET = 'Zanzibar-4711';

    private TokenSigner $signer;

    /** @var resource */
    private $log;

    protected function setUp(): void
    {
        parent::setUp();
        $log = fopen('php://memory', 'rw');
        self::assertIsResource($log);
        $this->log = $log;
        self::getContainer()->set('access_log', new Logger('info', $this->log));
        $this->signer = TokenSigner::es256();
        $this->send('POST', '/types', '{"name": "unit", "description": "A unit.", "fields": [{"name": "name", "kind": "text", "classification": "public", "description": "Its name."}]}');
        $this->send('POST', '/types', '{"name": "contract", "description": "A contract.", "fields": [{"name": "unit", "kind": "reference", "to": "unit", "classification": "public", "description": "Whose it is."}, {"name": "title", "kind": "text", "classification": "internal", "description": "Its title."}]}');
        $this->send('PUT', '/profiles/unit_worker', '{"description": "Reads.", "parameters": ["unit"], "types": {"contract": {"filter": "unit == given.unit", "classifications": {"internal": "show"}, "fields": {"title": "mask"}}, "unit": {}}}');
        $this->send('PUT', '/objects/unit/' . self::UNIT, '{"name": "a"}', caller: 'anna');
        $this->send('PUT', '/objects/contract/' . self::UNIT, \sprintf('{"unit": "%s", "title": "One"}', self::UNIT), caller: 'anna');
        $this->register();
        $this->lines();
    }

    public function testASignedTokenReadsAsOneOfTheStore(): void
    {
        // GIVEN
        $issued = self::json($this->send('POST', '/access-tokens', \sprintf('{"profile": "unit_worker", "values": {"unit": "%s"}, "actor": "u-17"}', self::UNIT)))['token'];
        self::assertIsString($issued);

        foreach (['/objects/contract/' . self::UNIT, '/objects/contract', '/types', '/objects/unit', '/objects/other'] as $path) {
            // WHEN
            [$signed, $expected] = [$this->read($path, $this->signer->sign($this->claims())), $this->read($path, $issued)];

            // THEN
            self::assertSame([$expected->getStatusCode(), $expected->getContent()], [$signed->getStatusCode(), $signed->getContent()], $path);
        }

        self::assertSame(200, $this->read('/objects/contract/' . self::UNIT, $this->signer->sign($this->claims()))->getStatusCode());
    }

    public function testEveryRefusalHasTheSameWordsAndTheLogSaysWhy(): void
    {
        // GIVEN
        $attacker = TokenSigner::es256();
        $now = time();
        $tokens = [
            'a signed token that cannot be read, or does not say by whom and with which key. Profile: not known.' => $this->signer->sign($this->claims(['iss' => [self::SECRET]])),
            'a signed token of an issuer that is not registered. Profile: not known.' => $this->signer->sign($this->claims(['iss' => self::SECRET])),
            'a signed token that names a key its issuer does not have. Profile: not known. Issuer: north.' => $this->signer->sign($this->claims(), ['kid' => self::SECRET]),
            'a signed token that was not signed with the key and the algorithm of its issuer. Profile: not known. Issuer: north.' => $attacker->sign($this->claims()),
            'a signed token that is not for this store. Profile: not known. Issuer: north.' => $this->signer->sign($this->claims(['aud' => self::SECRET])),
            'a signed token that does not say when it was issued and when it ends. Profile: not known. Issuer: north.' => $this->signer->sign(array_diff_key($this->claims(), ['exp' => 1])),
            'a signed token that is valid for longer than its issuer may say. Profile: not known. Issuer: north.' => $this->signer->sign($this->claims(['exp' => $now + 9999])),
            'a signed token from the future. Profile: not known. Issuer: north.' => $this->signer->sign($this->claims(['iat' => $now + 100])),
            'an ended token. Profile: not known. Issuer: north.' => $this->signer->sign($this->claims(['iat' => $now - 200, 'exp' => $now - 100])),
            'a signed token that names no profile its issuer may give. Profile: not known. Issuer: north.' => $this->signer->sign($this->claims(['profile' => self::SECRET])),
            'the token has no value for a parameter. Profile: unit_worker. Issuer: north.' => $this->signer->sign(array_diff_key($this->claims(), ['unit_id' => 1])),
            'a signed token with a claim that is not one value. Profile: unit_worker. Issuer: north.' => $this->signer->sign($this->claims(['unit_id' => [self::SECRET]])),
            'a signed token that does not say who reads, or not as it can be kept. Profile: unit_worker. Issuer: north.' => $this->signer->sign($this->claims(['sub' => self::SECRET . "\n"])),
            'a value of the token does not fit its field. Profile: unit_worker. Issuer: north.' => $this->signer->sign($this->claims(['unit_id' => self::SECRET])),
            'a token that is too large. Profile: not known.' => $this->signer->sign($this->claims(['groups' => str_repeat('a', SignedTokenText::MAX_BYTES)])),
            'no token, or a malformed one. Profile: not known.' => 'a.b',
        ];
        $without = $this->read('/objects/contract', null);
        $this->lines();

        foreach ($tokens as $reason => $token) {
            // WHEN
            $answer = $this->read('/objects/contract', $token);

            // THEN
            self::assertSame([401, $without->getContent()], [$answer->getStatusCode(), $answer->getContent()], $reason);
            self::assertEquals(array_diff_key($without->headers->all(), ['date' => 1]), array_diff_key($answer->headers->all(), ['date' => 1]), $reason);
            $line = $this->lines();
            self::assertStringEndsWith('[info] Access refused with 401: ' . $reason . "\n", $line);
            self::assertSame(1, substr_count($line, "\n"));
            self::assertStringNotContainsString(self::SECRET, $line);
        }
    }

    public function testATokenIsTakenUpToItsLimit(): void
    {
        // GIVEN
        $token = fn(int $padding): string => $this->signer->sign($this->claims(['groups' => str_repeat('a', $padding)]));
        $padding = 5000;

        while (\strlen($token($padding + 1)) <= SignedTokenText::MAX_BYTES) {
            ++$padding;
        }

        // THEN
        self::assertSame([200, 401], [$this->read('/objects/contract', $token($padding))->getStatusCode(), $this->read('/objects/contract', $token($padding + 1))->getStatusCode()]);
    }

    public function testASignedTokenIsNotTakenFromAnAddress(): void
    {
        // GIVEN
        $token = $this->signer->sign($this->claims());

        // WHEN
        $answer = $this->read('/files/contract/' . self::UNIT . '?access_token=' . $token, null);

        // THEN
        self::assertProblem(401, [], $answer);
        self::assertStringEndsWith("a token in the address that is not for one file. Profile: not known.\n", $line = $this->lines());
        self::assertStringNotContainsString(substr($token, 0, 20), $line);
    }

    public function testASignedTokenCannotBeEnded(): void
    {
        // GIVEN
        $token = $this->signer->sign($this->claims());

        // WHEN
        $answer = $this->send('DELETE', '/access-tokens', headers: ['Authorization' => 'Bearer ' . $token]);

        // THEN
        self::assertProblem(409, [], $answer);
        self::assertStringNotContainsString(substr($token, 0, 20), (string) $answer->getContent());
        self::assertSame(200, $this->read('/objects/contract', $token)->getStatusCode());
    }

    #[TestWith([['issued_after' => '2999-01-01T00:00:00Z']])]
    #[TestWith([['audience' => 'another']])]
    #[TestWith([['issuer' => 'another']])]
    public function testAChangedRegistrationCountsWithTheNextRequest(mixed $members): void
    {
        // GIVEN
        self::assertIsArray($members);
        $token = $this->signer->sign($this->claims());
        $before = $this->read('/objects/contract', $token);

        // WHEN
        $this->register($members);

        // THEN
        self::assertSame([200, 401], [$before->getStatusCode(), $this->read('/objects/contract', $token)->getStatusCode()]);
    }

    public function testWhoChangedAnIssuerIsALineInTheLog(): void
    {
        // WHEN
        $this->register(['description' => self::SECRET]);
        $this->send('DELETE', '/issuers/north', caller: 'operations/bob');

        // THEN
        $lines = $this->lines();
        self::assertStringContainsString('[info] Issuer north saved by operations/anna, now at revision 2.', $lines);
        self::assertStringContainsString('[info] Issuer north deleted by operations/bob.', $lines);
        self::assertSame(2, substr_count($lines, "\n"));
    }

    /** @return string what was written since the last time */
    private function lines(): string
    {
        rewind($this->log);
        $lines = (string) stream_get_contents($this->log);
        ftruncate($this->log, 0);

        return $lines;
    }

    private function read(string $path, ?string $token): Response
    {
        return $this->send('GET', $path, headers: ['Authorization' => $token === null ? null : 'Bearer ' . $token]);
    }

    /** @param array<array-key, mixed> $members */
    private function register(array $members = []): void
    {
        self::assertLessThan(300, $this->send('PUT', '/issuers/north', json_encode($members + [
            'description' => 'Signs its own.',
            'issuer' => 'https://login.north.example',
            'audience' => 'https://store.example.org',
            'keys' => [$this->signer->registered()],
            'profiles' => ['unit_worker'],
            'profile_claim' => 'profile',
            'values' => ['unit' => ['claim' => 'unit_id']],
            'actor_claim' => 'sub',
        ], \JSON_THROW_ON_ERROR), caller: 'operations/anna')->getStatusCode());
    }

    /**
     * @param array<string, mixed> $claims
     *
     * @return array<string, mixed>
     */
    private function claims(array $claims = []): array
    {
        return $claims + ['iss' => 'https://login.north.example', 'aud' => 'https://store.example.org', 'iat' => time(), 'exp' => time() + 800, 'sub' => 'u-17', 'unit_id' => self::UNIT];
    }
}
