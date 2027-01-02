<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Access;

final class WhatCanBeWrittenTest extends AccessApiTestCase
{
    public function testADefinitionSaysWhatItsReaderMayDo(): void
    {
        // GIVEN
        $rule = ['filter' => 'unit == given.unit', 'classifications' => ['internal' => 'write'], 'fields' => ['scan' => 'mask', 'unit' => 'show']];
        $writes = $this->access()->token('writer', ['contract' => $rule + ['may' => ['change' => ['filter' => 'unit != null']]]], ['unit' => self::UNIT]);
        $reads = $this->access()->token('reader', ['contract' => $rule], ['unit' => self::UNIT]);

        // WHEN
        $shown = $this->send('GET', '/types/contract', headers: ['Authorization' => 'Bearer ' . $writes]);
        $other = $this->send('GET', '/types/contract', headers: ['Authorization' => 'Bearer ' . $reads]);

        // THEN
        self::assertSame(['change'], self::json($shown)['may'] ?? null);
        self::assertSame(1, substr_count((string) $shown->getContent(), '"writable":true'));
        self::assertMatchesRegularExpression('/"name":"title"[^}]*"writable":true/', (string) $shown->getContent());
        self::assertStringNotContainsString('unit !=', (string) $shown->getContent());
        self::assertSame(['version', 'definition'], array_keys(self::json($other)));
        self::assertStringNotContainsString('writable', (string) $other->getContent());
    }

    public function testAChangeOfATypeNamesAProfileThatCanWriteNoMore(): void
    {
        // GIVEN
        $this->send('PUT', '/profiles/writer', '{"description": "Writes.", "types": {"unit": {"classifications": {"public": "write"}, "may": {"change": {"filter": "size == 1"}}}}}');
        self::assertProblem(422, [['pointer' => '/types/unit/may/change/filter', 'code' => 'query.unknown_field']], $this->send('PUT', '/profiles/writer', '{"description": "Writes.", "types": {"unit": {"classifications": {"public": "write"}, "may": {"change": {"filter": "size == 1"}}}}}'));
        $this->send('PUT', '/profiles/writer', '{"description": "Writes.", "types": {"unit": {"classifications": {"public": "write"}, "may": {"create": {}}}}}');

        // WHEN
        $changed = $this->send('PUT', '/types/unit', '{"name": "unit", "description": "A unit.", "fields": [{"name": "name", "kind": "text", "classification": "public", "description": "Its name."}, {"name": "rows", "kind": "list", "classification": "public", "description": "Its rows.", "of": {"kind": "structure", "fields": [{"name": "size", "kind": "integer", "classification": "secret", "description": "Its size."}, {"name": "colour", "kind": "text", "classification": "public", "description": "Its colour."}]}}]}');

        // THEN
        self::assertSame(200, $changed->getStatusCode(), (string) $changed->getContent());
        $profile = ((array) self::json($changed)['profiles'])[0] ?? null;
        self::assertIsArray($profile);
        self::assertSame(['name', 'findings', 'shows_more', 'no_longer_writes'], array_keys($profile));
        self::assertSame([], $profile['findings']);
        self::assertSame([['pointer' => '/types/unit/may/create', 'code' => 'profile.part_not_writable']], array_map(static fn(mixed $one): array => array_diff_key((array) $one, ['message' => true]), (array) $profile['no_longer_writes']));
    }
}
