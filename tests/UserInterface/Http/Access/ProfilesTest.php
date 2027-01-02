<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Access;

use App\Domain\Access\Document\AccessDocuments;
use Symfony\Component\HttpFoundation\Response;

final class ProfilesTest extends AccessApiTestCase
{
    public function testASavedProfileIsReadWhereTheAnswerPoints(): void
    {
        // WHEN
        $saved = $this->send('PUT', '/profiles/unit_worker', self::PROFILE);
        $read = $this->send('GET', (string) $saved->headers->get('Location'));

        // THEN
        self::assertSame([201, '/profiles/unit_worker', '{"name":"unit_worker"}'], [$saved->getStatusCode(), $saved->headers->get('Location'), $saved->getContent()]);
        self::assertSame([200, self::PROFILE], [$read->getStatusCode(), $read->getContent()]);
    }

    public function testAProfileIsReplacedAsAWhole(): void
    {
        // GIVEN
        $this->send('PUT', '/profiles/unit_worker', self::PROFILE);

        // WHEN
        $replaced = $this->send('PUT', '/profiles/unit_worker', '{"description": "Sees units.", "types": {"unit": {}}}');

        // THEN
        self::assertSame([204, ''], [$replaced->getStatusCode(), $replaced->getContent()]);
        self::assertSame('{"description":"Sees units.","types":{"unit":{}}}', $this->send('GET', '/profiles/unit_worker')->getContent());
    }

    public function testAProfileIsNotSavedOverTheChangeOfSomebodyElse(): void
    {
        // GIVEN
        $other = '{"description": "Sees units.", "types": {"unit": {}}}';
        $save = fn(string $profile, string $expected): Response => $this->send('PUT', '/profiles/unit_worker', $profile, headers: ['Expected-Revision' => $expected]);

        // WHEN
        $created = $save(self::PROFILE, '0');
        $replaced = $save($other, '1');
        $late = $save(self::PROFILE, '1');

        // THEN
        self::assertSame([201, '1'], [$created->getStatusCode(), $created->headers->get('Object-Revision')]);
        self::assertSame([204, '2'], [$replaced->getStatusCode(), $replaced->headers->get('Object-Revision')]);
        self::assertProblem(412, [], $late);
        self::assertSame('2', $this->send('GET', '/profiles/unit_worker')->headers->get('Object-Revision'));
        self::assertProblem(400, [['header' => 'Expected-Revision', 'code' => 'header.not_valid']], $save($other, 'x'));
    }

    public function testEveryFindingIsAtItsPointer(): void
    {
        // WHEN
        $response = $this->send('PUT', '/profiles/unit_worker', '{"description": "A.", "parameters": ["unit", "year"], "types": {"offer": {}, "contract": {"filter": "unit == given.units and title == \'a\'", "fields": {"total": "show"}}}}');

        // THEN
        self::assertProblem(422, [
            ['pointer' => '/types/offer', 'code' => 'profile.unknown_type'],
            ['pointer' => '/types/contract/fields/total', 'code' => 'profile.unknown_field'],
            ['pointer' => '/types/contract/filter', 'code' => 'query.not_filterable'],
        ], $response);
        self::assertProblem(404, [], $this->send('GET', '/profiles/unit_worker'));
    }

    public function testParametersAndFiltersNameEachOther(): void
    {
        // WHEN
        $response = $this->send('PUT', '/profiles/unit_worker', '{"description": "A.", "parameters": ["year"], "types": {"contract": {"filter": "unit == given.unit"}}}');

        // THEN
        self::assertProblem(422, [
            ['pointer' => '/types/contract/filter', 'code' => 'profile.unknown_parameter'],
            ['pointer' => '/parameters/0', 'code' => 'profile.unused_parameter'],
        ], $response);
    }

    public function testABodyThatCannotBeReadIsRefused(): void
    {
        // GIVEN
        $largest = str_pad(self::PROFILE, AccessDocuments::MAX_PROFILE_BYTES);

        // THEN
        self::assertProblem(400, [['pointer' => '', 'code' => 'source.malformed_json']], $this->send('PUT', '/profiles/a', '{'));
        self::assertProblem(422, [['pointer' => '/types/unit/masks', 'code' => 'schema.additionalProperties']], $this->send('PUT', '/profiles/a', '{"description": "A.", "types": {"unit": {"masks": {}}}}'));
        self::assertProblem(415, [], $this->send('PUT', '/profiles/a', self::PROFILE, 'text/plain'));
        self::assertProblem(413, [], $this->send('PUT', '/profiles/a', $largest . ' '));
        self::assertSame(201, $this->send('PUT', '/profiles/a', $largest)->getStatusCode());
    }

    public function testANameThatCannotBeOneIsRefused(): void
    {
        foreach (['PUT', 'GET', 'DELETE'] as $method) {
            // WHEN
            $response = $this->send($method, '/profiles/Unit', self::PROFILE);

            // THEN
            self::assertProblem(400, [['parameter' => 'name', 'code' => 'path.not_valid']], $response);
        }
    }

    public function testADeletedProfileIsGone(): void
    {
        // GIVEN
        $this->send('PUT', '/profiles/unit_worker', self::PROFILE);

        // WHEN
        $deleted = $this->send('DELETE', '/profiles/unit_worker');

        // THEN
        self::assertSame(204, $deleted->getStatusCode());
        self::assertProblem(404, [], $this->send('GET', '/profiles/unit_worker'));
        self::assertProblem(404, [], $this->send('DELETE', '/profiles/unit_worker'));
    }

    public function testProfilesAreListedByName(): void
    {
        // GIVEN
        foreach (['b', 'a', 'c'] as $name) {
            $this->send('PUT', '/profiles/' . $name, self::PROFILE, caller: $name === 'a' ? 'billing/anna' : null);
        }

        // WHEN
        $first = $this->send('GET', '/profiles?limit=2');
        $second = $this->send('GET', '/profiles?limit=2&cursor=b');

        // THEN
        $entry = static fn(string $name, ?string $by): array => ['name' => $name, 'description' => 'Looks after the contracts of one unit.', 'changed_by' => $by];
        $kept = static fn(Response $page): array => array_map(static function (mixed $one): array {
            self::assertIsArray($one);
            self::assertIsString($one['changed_at']);

            return array_diff_key($one, ['changed_at' => true]);
        }, (array) self::json($page)['profiles']);
        self::assertSame([[$entry('a', 'billing/anna'), $entry('b', null)], 'b'], [$kept($first), self::json($first)['next']]);
        self::assertSame([[$entry('c', null)], null], [$kept($second), self::json($second)['next']]);
        self::assertCount(3, (array) self::json($this->send('GET', '/profiles'))['profiles']);
    }

    public function testAListThatCannotBeGivenIsRefused(): void
    {
        self::assertProblem(400, [['parameter' => 'limit', 'code' => 'query.not_valid'], ['parameter' => 'cursor', 'code' => 'query.not_valid']], $this->send('GET', '/profiles?limit=101&cursor=A'));
        self::assertProblem(400, [['parameter' => 'q', 'code' => 'query.unknown_parameter']], $this->send('GET', '/profiles?q=a'));
    }
}
