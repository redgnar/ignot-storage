<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Access;

use App\Tests\UserInterface\Http\ApiTestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/** Contracts of two units, read with tokens that an application asked for. */
final class ReadingTest extends ApiTestCase
{
    private const string UNIT = '0195c1a2-7b3e-7f10-9c44-0000000000a1';

    private const string OTHER_UNIT = '0195c1a2-7b3e-7f10-9c44-0000000000a2';

    private const string MINE = '0195c1a2-7b3e-7f10-9c44-0000000000b1';

    private const string OTHER = '0195c1a2-7b3e-7f10-9c44-0000000000b2';

    private const string NEVER = '0195c1a2-7b3e-7f10-9c44-0000000000b3';

    private const string SCAN = '0195c1a2-7b3e-7f10-9c44-0000000000c1';

    private const string PLAN = '0195c1a2-7b3e-7f10-9c44-0000000000c2';

    private const array SHOW = ['public' => 'show'];

    protected function setUp(): void
    {
        parent::setUp();
        $field = static fn(string $name, array $members): array => ['name' => $name, 'classification' => 'public', 'description' => 'A field.'] + $members;
        $this->put('POST', '/types', ['name' => 'unit', 'description' => 'A unit.', 'fields' => [$field('name', ['kind' => 'text'])]]);
        $this->put('POST', '/types', ['name' => 'contract', 'description' => 'A contract.', 'versioned' => true, 'audited' => true, 'fields' => [
            $field('unit', ['kind' => 'reference', 'to' => 'unit']),
            $field('seat', ['kind' => 'structure', 'fields' => [$field('of', ['kind' => 'reference', 'to' => 'unit'])]]),
            $field('others', ['kind' => 'list', 'of' => ['kind' => 'reference', 'to' => 'unit']]),
            $field('parts', ['kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => [$field('of', ['kind' => 'reference', 'to' => 'unit'])]]]),
            $field('after', ['kind' => 'reference', 'to' => 'contract']),
            $field('scan', ['kind' => 'file']),
            $field('plan', ['kind' => 'file']),
        ]]);

        foreach ([self::UNIT, self::OTHER_UNIT] as $unit) {
            $this->put('PUT', '/objects/unit/' . $unit, ['name' => 'a']);
        }

        foreach ([self::SCAN => 'scan', self::PLAN => 'plan'] as $file => $of) {
            $this->upload($file, $of);
        }

        $this->put('PUT', '/objects/contract/' . self::MINE, ['unit' => self::UNIT, 'scan' => self::SCAN, 'plan' => self::PLAN]);
        $this->put('PUT', '/objects/contract/' . self::OTHER, ['unit' => self::OTHER_UNIT]);
        $this->profile('worker', ['contract' => ['filter' => 'unit == given.unit', 'classifications' => self::SHOW]], ['unit']);
    }

    #[TestWith([''])]
    #[TestWith(['/revisions'])]
    #[TestWith(['/revisions/1'])]
    #[TestWith(['/audit'])]
    #[TestWith(['/referrers'])]
    public function testAnObjectOutsideTheFilterIsLikeOneThatNeverWas(string $way): void
    {
        // GIVEN
        $token = $this->worker();

        // WHEN
        $mine = $this->read($token, '/objects/contract/' . self::MINE . $way);
        $other = $this->read($token, '/objects/contract/' . self::OTHER . $way);
        $never = $this->read($token, '/objects/contract/' . self::NEVER . $way);

        // THEN
        self::assertSame(200, $mine->getStatusCode());
        self::assertProblem(404, [], $other);
        self::assertSame($never->getContent(), strtr((string) $other->getContent(), [self::OTHER => self::NEVER]));
        self::assertSame([200, 404], array_map(fn(string $id): int => $this->read($token, '/objects/contract/' . $id . $way, 'HEAD')->getStatusCode(), [self::MINE, self::OTHER]));
    }

    public function testADefinitionNamesNoTypeThatIsNotThere(): void
    {
        // GIVEN
        $token = $this->worker();

        // WHEN
        $definition = (string) $this->read($token, '/types/contract')->getContent();

        // THEN
        self::assertStringNotContainsString('"unit","kind":"reference","to"', $definition);
        self::assertStringNotContainsString('"to":"unit"', $definition);
        self::assertSame(1, substr_count($definition, '"to":"contract"'));
        self::assertSame(4, substr_count((string) $this->send('GET', '/types/contract')->getContent(), '"to":"unit"'));
        self::assertSame(['contract'], array_column((array) self::json($this->read($token, '/types'))['types'], 'name'));
        self::assertSame($this->read($token, '/types/never')->getContent(), strtr((string) $this->read($token, '/types/unit')->getContent(), ['unit' => 'never']));
    }

    /** Whoever could tell a right guess from a wrong one would learn the names of what is not there. */
    public function testNoRefusalTellsATypeThatIsNotThereFromOneThatNeverWas(): void
    {
        // GIVEN
        $token = $this->worker();
        $ask = fn(string $query): string => (string) $this->read($token, '/objects/contract?' . $query)->getContent();

        foreach (['select=%s{name}', 'filter=unit == \'/objects/%s/' . self::UNIT . '\'', 'filter=%s == 1', 'sort=%s'] as $query) {
            // THEN
            self::assertSame($ask(\sprintf($query, 'nothing')), strtr($ask(\sprintf($query, 'unit_')), ['unit_' => 'nothing']), $query);
            self::assertStringNotContainsString('of the type \"unit\"', $ask(\sprintf($query, 'unit')));
        }

        self::assertSame($ask('filter=unit == \'/objects/nothing/' . self::UNIT . '\''), $ask('filter=unit == \'/objects/unit/' . self::UNIT . '\''));
    }

    public function testATypeOfWhichNothingIsShownIsRefusedButItsReferencesAreNotToldOf(): void
    {
        // GIVEN
        $this->profile('nothing', ['contract' => ['classifications' => ['internal' => 'show']], 'unit' => ['classifications' => self::SHOW]]);
        $token = $this->token('nothing');

        foreach (['/types/contract', '/objects/contract', '/objects/contract/' . self::MINE, '/objects/contract/' . self::MINE . '/audit', '/files/contract/' . self::SCAN, '/changes/contract', '/objects/contract/' . self::NEVER] as $path) {
            // THEN
            self::assertProblem(403, [], $this->read($token, $path));
        }

        self::assertSame(['referrers' => []], self::json($this->read($token, '/objects/unit/' . self::UNIT . '/referrers')));
    }

    public function testWhatIsMaskedIsNamedBesideTheContent(): void
    {
        // GIVEN
        $this->put('PUT', '/objects/contract/' . self::MINE, ['unit' => self::UNIT, 'scan' => self::SCAN, 'seat' => ['of' => self::UNIT], 'parts' => [['of' => self::UNIT], ['of' => self::UNIT]]]);
        $this->profile('partial', ['contract' => ['classifications' => self::SHOW]]);
        $forScan = $this->token('partial', ['only' => ['type' => 'contract', 'id' => self::MINE, 'file' => 'scan']]);
        $this->profile('partial', ['contract' => ['classifications' => self::SHOW, 'fields' => ['unit' => 'mask', 'scan' => 'mask', 'seat' => 'mask', 'parts.of' => 'mask', 'plan' => 'hide']], 'unit' => ['classifications' => self::SHOW]]);
        $token = $this->token('partial');
        $expected = [
            'content' => ['unit' => null, 'seat' => null, 'others' => [], 'parts' => [['of' => null], ['of' => null]], 'after' => null, 'scan' => null],
            'masked' => ['/unit', '/seat', '/parts/0/of', '/parts/1/of', '/scan'],
        ];

        // THEN
        foreach (['', '?select=*', '/revisions/2'] as $way) {
            $read = self::json($this->read($token, '/objects/contract/' . self::MINE . $way));
            self::assertSame($expected, ['content' => $read['content'], 'masked' => $read['masked']], $way);
        }

        $definition = (array) self::json($this->read($token, '/types/contract'))['definition'];
        self::assertSame(['unit', 'seat', 'others', 'parts', 'after', 'scan'], array_column((array) $definition['fields'], 'name'));
        self::assertSame(
            ['kind' => 'list', 'name' => 'parts', 'classification' => 'public', 'description' => 'A field.', 'of' => ['kind' => 'structure', 'fields' => [['kind' => 'reference', 'name' => 'of', 'classification' => 'public', 'description' => 'A field.', 'to' => 'unit', 'masked' => true]]]],
            ((array) $definition['fields'])[3],
        );
        self::assertSame([['scan', true]], array_map(static fn(mixed $field): array => [((array) $field)['name'], ((array) $field)['masked'] ?? null], \array_slice((array) $definition['fields'], 5)));
        self::assertProblem(404, [], $this->read($token, '/files/contract/' . self::SCAN));
        self::assertProblem(404, [], $this->read(null, '/files/contract/' . self::SCAN . '?access_token=' . $forScan));
        self::assertSame(['others'], array_column((array) self::json($this->read($token, '/objects/unit/' . self::UNIT . '/referrers'))['referrers'], 'field'));
    }

    public function testAProfileThatIsReplacedCountsForTheTokensItHas(): void
    {
        // GIVEN
        $token = $this->worker();
        self::assertSame(200, $this->read($token, '/objects/contract/' . self::MINE)->getStatusCode());
        $list = fn(): int => \count((array) (self::json($this->read($token, '/objects/contract'))['objects'] ?? []));
        $before = $list();

        // WHEN
        $this->profile('worker', ['contract' => ['filter' => 'unit == null', 'classifications' => self::SHOW]]);
        $none = $list();
        $this->profile('worker', ['contract' => ['filter' => 'after == given.unit', 'classifications' => self::SHOW]], ['unit']);
        $another = $list();
        $this->profile('worker', ['contract' => ['filter' => 'unit == given.unit and after != given.after', 'classifications' => self::SHOW]], ['unit', 'after']);
        $unfilled = $this->read($token, '/objects/contract');

        // THEN
        self::assertSame([1, 0, 0], [$before, $none, $another]);
        self::assertProblem(401, [], $unfilled);
    }

    public function testATokenForOneFileOpensItFromAnAddressAndNothingElse(): void
    {
        // GIVEN
        $token = $this->token('worker', ['values' => ['unit' => self::UNIT], 'only' => ['type' => 'contract', 'id' => self::MINE, 'file' => 'scan']]);
        $scan = '/files/contract/' . self::SCAN;

        // WHEN
        $inAddress = $this->read(null, $scan . '?access_token=' . $token);

        // THEN
        self::assertSame(200, $inAddress->getStatusCode());
        self::assertTrue($inAddress->headers->hasCacheControlDirective('private'));
        self::assertSame(200, $this->read($token, $scan)->getStatusCode());
        self::assertProblem(404, [], $this->read(null, '/files/contract/' . self::PLAN . '?access_token=' . $token));
        self::assertProblem(404, [], $this->read(null, '/files/unit/' . self::SCAN . '?access_token=' . $token));

        foreach ([$this->worker(), $token] as $second) {
            self::assertProblem(401, [], $this->read($second, $scan . '?access_token=' . $token));
        }

        foreach (['/types', '/types/contract', '/objects/contract', '/objects/contract/' . self::MINE, '/objects/contract/' . self::MINE . '/revisions', '/changes/contract'] as $path) {
            $refused = $this->read(null, $path . '?access_token=' . $token);
            self::assertProblem(403, [], $refused);
            self::assertStringNotContainsString($token, $refused . $this->read($token, $path));
        }
    }

    public function testATagOfAFileIsWorthNothingWithoutAccess(): void
    {
        // GIVEN
        $token = $this->worker();
        $scan = '/files/contract/' . self::SCAN;
        $tag = (string) $this->read($token, $scan)->headers->get('ETag');
        self::assertSame(304, $this->read($token, $scan, tag: $tag)->getStatusCode());

        // WHEN
        $this->profile('worker', ['contract' => ['filter' => 'unit == given.unit and after == given.unit', 'classifications' => self::SHOW]], ['unit']);

        // THEN
        self::assertSame(404, $this->read($token, $scan, tag: $tag)->getStatusCode());
        self::assertSame(401, $this->read('x', $scan, tag: $tag)->getStatusCode());
    }

    public function testChangesAreForAProfileWithoutAFilter(): void
    {
        // GIVEN
        $this->profile('auditor', ['contract' => ['classifications' => self::SHOW]]);

        // THEN
        self::assertProblem(403, [], $this->read($this->worker(), '/changes/contract'));
        self::assertProblem(403, [], $this->read($this->worker(), '/changes/contract?after=latest'));
        self::assertSame(200, $this->read($this->token('auditor'), '/changes/contract')->getStatusCode());
        self::assertSame(200, $this->read($this->token('auditor'), '/changes/contract?after=latest')->getStatusCode());
    }

    private function worker(): string
    {
        return $this->token('worker', ['values' => ['unit' => self::UNIT]]);
    }

    /** @param array<string, mixed> $more */
    private function token(string $profile, array $more = []): string
    {
        $token = self::json($this->put('POST', '/access-tokens', ['profile' => $profile, 'actor' => 'u-17'] + $more))['token'];
        self::assertIsString($token);

        return $token;
    }

    /**
     * @param array<string, mixed> $types
     * @param list<string> $parameters
     */
    private function profile(string $name, array $types, array $parameters = []): void
    {
        $this->put('PUT', '/profiles/' . $name, ['description' => 'Reads.', 'types' => $types, 'parameters' => $parameters]);
    }

    /** @param array<string, mixed> $document */
    private function put(string $method, string $path, array $document): Response
    {
        $response = $this->send($method, $path, json_encode($document, \JSON_THROW_ON_ERROR), caller: 'anna');
        self::assertTrue($response->isSuccessful(), $response->getContent() . $path);

        return $response;
    }

    private function upload(string $id, string $field): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'file');
        file_put_contents($path, $id);
        $response = $this->send('PUT', '/files/contract/' . $id . '?field=' . $field, type: 'multipart/form-data', caller: 'anna', files: ['file' => new UploadedFile($path, 'a.txt', 'text/plain', test: true)]);
        unlink($path);
        self::assertSame(201, $response->getStatusCode());
    }

    private function read(?string $token, string $address, string $method = 'GET', ?string $tag = null): Response
    {
        return $this->send($method, $address, headers: ($token === null ? ['Authorization' => null] : ['Authorization' => 'Bearer ' . $token]) + ($tag === null ? [] : ['If-None-Match' => $tag]));
    }
}
