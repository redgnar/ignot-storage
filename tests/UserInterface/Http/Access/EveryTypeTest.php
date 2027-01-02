<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Access;

use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Response;

/** A profile with a rule for every type, and what becomes of a type that is defined later. */
final class EveryTypeTest extends AccessApiTestCase
{
    private const string EVERYBODY = '{"description":"Sees what is public.","types":{"*":{"classifications":{"public":"show"}},"contract":{"classifications":{"internal":"show"}}}}';

    public function testATypeThatIsDefinedLaterIsOpenAsFarAsItsClassificationsSay(): void
    {
        // GIVEN
        $saved = $this->send('PUT', '/profiles/everybody', self::EVERYBODY);
        $token = $this->token('everybody');

        // WHEN
        $defined = $this->define('machine', ['name' => 'public', 'price' => 'finance']);
        $again = $this->define('machine', ['name' => 'public', 'price' => 'finance']);
        $closed = $this->define('salary', ['amount' => 'finance']);
        $this->send('PUT', '/objects/machine/' . self::UNIT, '{"name": "Lathe", "price": "5"}', caller: 'anna');

        // THEN
        self::assertSame([201, '{"name":"everybody","opens":["contract","unit"]}'], [$saved->getStatusCode(), $saved->getContent()]);
        self::assertSame(
            '{"name":"machine","profiles":[{"name":"everybody","findings":[],"shows_more":[{"field":"name","from":"hide","to":"show","message":"It was hidden, and is shown now."}]}]}',
            $defined->getContent(),
        );
        self::assertSame([201, $defined->getContent()], [$again->getStatusCode(), $again->getContent()]);
        self::assertSame([201, '{"name":"salary"}'], [$closed->getStatusCode(), $closed->getContent()]);
        self::assertSame(['name' => 'Lathe'], self::json($this->read($token, '/objects/machine/' . self::UNIT))['content']);
        self::assertStringNotContainsString('price', $this->read($token, '/types/machine')->getContent() . $this->read($token, '/objects/machine?filter=name%20%3D%3D%201')->getContent());
        self::assertSame(['contract', 'machine', 'salary', 'unit'], array_column((array) self::json($this->read($token, '/types'))['types'], 'name'));
        self::assertSame(['contract', 'machine', 'unit'], array_column((array) self::json($this->read($token, '/changes'))['types'], 'type'));
        self::assertSame(403, $this->read($token, '/objects/salary')->getStatusCode());
        self::assertSame(404, $this->read($token, '/objects/ghost')->getStatusCode());
    }

    public function testATypeThatIsNamedHasItsOwnRuleAlone(): void
    {
        // GIVEN
        $this->send('PUT', '/profiles/everybody', '{"description": "A.", "types": {"*": {"classifications": {"public": "show"}}, "contract": {"classifications": {"internal": "show"}}, "unit": {}}}');
        $token = $this->token('everybody');

        // THEN
        self::assertSame(['title', 'scan'], array_keys((array) (self::json($this->read($token, '/types/contract/schema'))['properties'] ?? [])));
        self::assertSame(403, $this->read($token, '/objects/unit')->getStatusCode());
    }

    public function testTheAnswerSaysWhatIsOpenNow(): void
    {
        // GIVEN
        $this->send('PUT', '/profiles/everybody', self::EVERYBODY);

        // WHEN
        $replaced = $this->send('PUT', '/profiles/everybody', '{"description": "A.", "types": {"*": {"classifications": {"internal": "mask"}}}}');
        $nothing = $this->send('PUT', '/profiles/everybody', '{"description": "A.", "types": {"*": {}}}');
        $named = $this->send('PUT', '/profiles/everybody', self::PROFILE);

        // THEN
        self::assertSame([200, '{"name":"everybody","opens":["contract"]}', null], [$replaced->getStatusCode(), $replaced->getContent(), $replaced->headers->get('Location')]);
        self::assertSame([200, '{"name":"everybody","opens":[]}'], [$nothing->getStatusCode(), $nothing->getContent()]);
        self::assertSame([204, ''], [$named->getStatusCode(), $named->getContent()]);
    }

    public function testItIsReadAsItWasSent(): void
    {
        // WHEN
        $this->send('PUT', '/profiles/everybody', self::EVERYBODY);

        // THEN
        self::assertSame(self::EVERYBODY, $this->send('GET', '/profiles/everybody')->getContent());
    }

    public function testARuleForEveryTypeNamesNoField(): void
    {
        // WHEN
        $response = $this->send('PUT', '/profiles/everybody', '{"description": "A.", "parameters": ["unit"], "types": {"*": {"filter": "unit == given.unit", "fields": {"title": "show"}}}}');

        // THEN
        self::assertProblem(422, [
            ['pointer' => '/types/*/filter', 'code' => 'profile.not_for_every_type'],
            ['pointer' => '/types/*/fields', 'code' => 'profile.not_for_every_type'],
        ], $response);
    }

    public function testAChangeThatHidesAllOfATypeNamesTheRuleForEveryType(): void
    {
        // GIVEN
        $this->send('PUT', '/profiles/everybody', '{"description": "A.", "types": {"*": {"classifications": {"public": "show"}}}}');

        // WHEN
        $changed = $this->send('PUT', '/types/unit', '{"name": "unit", "description": "A unit.", "fields": [{"name": "name", "kind": "text", "classification": "internal", "description": "Its name."}]}');

        // THEN
        self::assertSame('{"profiles":[{"name":"everybody","findings":[{"pointer":"\/types\/*","code":"profile.shows_nothing","message":"The profile shows no field of the type any more."}],"shows_more":[]}]}', $changed->getContent());
    }

    #[TestWith(['ghost', 'token.unknown_type', '/only/type'])]
    #[TestWith(['unit', 'token.not_one_file', '/only/file'])]
    public function testATokenForOneFileNeedsATypeThatIsThere(string $type, string $code, string $pointer): void
    {
        // GIVEN
        $this->send('PUT', '/profiles/everybody', self::EVERYBODY);

        // WHEN
        $response = $this->send('POST', '/access-tokens', \sprintf('{"profile": "everybody", "actor": "u-17", "only": {"type": "%s", "id": "%s", "file": "scan"}}', $type, self::UNIT));

        // THEN
        self::assertProblem(422, [['pointer' => $pointer, 'code' => $code]], $response);
    }

    /** @param array<string, string> $fields the classification of each */
    private function define(string $name, array $fields): Response
    {
        $fields = array_map(static fn(string $field, string $classification): array => ['name' => $field, 'kind' => 'text', 'classification' => $classification, 'description' => 'A field.'], array_keys($fields), $fields);

        return $this->send('POST', '/types', json_encode(['name' => $name, 'description' => 'A type.', 'fields' => $fields], \JSON_THROW_ON_ERROR));
    }

    private function token(string $profile): string
    {
        $token = self::json($this->send('POST', '/access-tokens', \sprintf('{"profile": "%s", "actor": "u-17"}', $profile)))['token'];
        self::assertIsString($token);

        return $token;
    }

    private function read(string $token, string $address): Response
    {
        return $this->send('GET', $address, headers: ['Authorization' => 'Bearer ' . $token]);
    }
}
