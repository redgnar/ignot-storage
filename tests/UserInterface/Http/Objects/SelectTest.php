<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Objects;

use App\Tests\UserInterface\Http\ApiTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class SelectTest extends ApiTestCase
{
    private const string ID = '0195c1a2-7b3e-7f10-9c44-00000000000';

    protected function setUp(): void
    {
        parent::setUp();
        $field = '"classification": "public", "description": "A field."';
        $types = [
            '{"name": "customer", "description": "A customer.", "versioned": true, "fields": [{"name": "name", "kind": "text", %1$s}, {"name": "note", "kind": "text", %1$s}, {"name": "parent", "kind": "reference", "to": "customer", %1$s}]}',
            '{"name": "address", "description": "An address.", "fields": [{"name": "customer", "kind": "reference", "to": "customer", "on_delete": "cascade", "required": true, %1$s}, {"name": "city", "kind": "text", %1$s}]}',
            '{"name": "order", "description": "An order.", "fields": [{"name": "customer", "kind": "reference", "to": "customer", %1$s}, {"name": "delivery", "kind": "structure", "fields": [{"name": "note", "kind": "text", %1$s}, {"name": "to", "kind": "reference", "to": "address", %1$s}], %1$s}, {"name": "items", "kind": "list", "of": {"kind": "structure", "fields": [{"name": "name", "kind": "text", %1$s}, {"name": "for", "kind": "reference", "to": "customer", %1$s}]}, %1$s}, {"name": "others", "kind": "list", "of": {"kind": "reference", "to": "customer"}, %1$s}]}',
        ];

        foreach ($types as $type) {
            self::assertSame(201, $this->send('POST', '/types', \sprintf($type, $field))->getStatusCode());
        }

        foreach ([
            'customer/' . self::ID . '1' => '{"name": "Anna", "note": "x"}',
            'customer/' . self::ID . '2' => '{"name": "Ewa", "parent": "' . self::ID . '1"}',
            'address/' . self::ID . '3' => '{"customer": "' . self::ID . '2", "city": "Lublin"}',
            'order/' . self::ID . '4' => '{"customer": "' . self::ID . '2", "delivery": {"note": "n", "to": "' . self::ID . '3"}, "items": [{"name": "a"}, {"name": "b", "for": "' . self::ID . '1"}], "others": ["' . self::ID . '1"]}',
        ] as $path => $content) {
            self::assertSame(201, $this->send('PUT', '/objects/' . $path, $content, caller: 'anna')->getStatusCode());
        }
    }

    /** @param array<string, mixed> $content */
    #[DataProvider('selections')]
    public function testOnlyWhatWasSelectedIsShown(string $path, array $content): void
    {
        // WHEN
        $answer = self::json($this->send('GET', '/objects/' . $path));

        // THEN
        self::assertSame($content, $answer['content']);
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function selections(): iterable
    {
        $order = 'order/' . self::ID . '4';
        $customer = 'customer/' . self::ID . '2';
        $anna = ['id' => self::ID . '1', 'name' => 'Anna'];

        yield 'some fields' => [$order . '?select=others,customer', ['others' => [self::ID . '1'], 'customer' => self::ID . '2']];
        yield 'a reference' => [$order . '?select=customer{name,note,parent{name}}', ['customer' => ['id' => self::ID . '2', 'name' => 'Ewa', 'note' => null, 'parent' => $anna]]];
        yield 'a list of references' => [$order . '?select=others{name}', ['others' => [$anna]]];
        yield 'some of a structure and of a list' => [$order . '?select=delivery{note},items{for}', ['delivery' => ['note' => 'n'], 'items' => [[], ['for' => self::ID . '1']]]];
        yield 'references in a structure and in a list' => [$order . '?select=delivery{to{city}},items{*,for{name}}', ['delivery' => ['to' => ['id' => self::ID . '3', 'city' => 'Lublin']], 'items' => [['name' => 'a'], ['name' => 'b', 'for' => $anna]]]];
        yield 'what depends on it' => [$customer . '?select=name,address{city,customer{name}}', ['name' => 'Ewa', 'address' => ['objects' => [['id' => self::ID . '3', 'city' => 'Lublin', 'customer' => self::ID . '2']], 'next' => null]]];
        yield 'a reference without a value' => ['customer/' . self::ID . '1?select=parent{name}', ['parent' => null]];
        yield 'fields of a revision' => [$customer . '/revisions/1?select=name', ['name' => 'Ewa']];
    }

    public function testAListShowsWhatWasSelected(): void
    {
        // WHEN
        $page = self::json($this->send('GET', '/objects/customer?select=address{city}&sort=-id'));

        // THEN
        self::assertSame([
            ['address' => ['objects' => [['id' => self::ID . '3', 'city' => 'Lublin']], 'next' => null]],
            ['address' => ['objects' => [], 'next' => null]],
        ], array_column((array) $page['objects'], 'content'));
    }

    /** @param list<array<string, string>> $errors */
    #[DataProvider('refused')]
    public function testASelectionIsRefused(string $path, array $errors): void
    {
        self::assertProblem(400, $errors, $this->send('GET', '/objects/' . $path));
    }

    /** @return iterable<string, array{string, list<array<string, string>>}> */
    public static function refused(): iterable
    {
        $not = static fn(string $code): array => [['parameter' => 'select', 'code' => $code]];

        yield 'a field that is not there' => ['customer/' . self::ID . '1?select=nothing', $not('query.unknown_field')];
        yield 'a reference of a revision' => ['customer/' . self::ID . '2/revisions/1?select=parent{name}', $not('query.not_valid')];
        yield 'a parameter nobody knows' => ['customer/' . self::ID . '1?fields=name', [['parameter' => 'fields', 'code' => 'query.unknown_parameter']]];
        yield 'a parameter nobody knows of a revision' => ['customer/' . self::ID . '2/revisions/1?fields=name', [['parameter' => 'fields', 'code' => 'query.unknown_parameter']]];
        yield 'too many levels' => ['order?select=customer{parent{parent{parent{name}}}}', $not('query.too_deep')];
    }
}
