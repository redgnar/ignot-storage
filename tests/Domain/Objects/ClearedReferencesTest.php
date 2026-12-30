<?php

declare(strict_types=1);

namespace App\Tests\Domain\Objects;

use App\Domain\Objects\ClearedReferences;
use App\Domain\Objects\ObjectContentParser;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Objects\ObjectKey;
use App\Domain\Objects\ObjectKeys;
use App\Domain\Types\TypeName;
use App\Tests\Domain\Types\DefinitionTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class ClearedReferencesTest extends DefinitionTestCase
{
    #[DataProvider('contents')]
    public function testOnlyTheReferencesToWhatIsGoneAreTakenOut(string $before, string $after): void
    {
        // GIVEN
        $reference = static fn(string $name, string $to): \stdClass => self::field(['name' => $name, 'kind' => 'reference', 'to' => $to, 'on_delete' => 'clear']);
        $fields = self::parse([
            self::field(['name' => 'note']),
            $reference('customer', 'customer'),
            $reference('order', 'order'),
            self::field(['name' => 'delivery', 'kind' => 'structure', 'fields' => [self::field(['name' => 'city']), $reference('to', 'customer')]]),
            self::field(['name' => 'items', 'kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => [self::field(['name' => 'name']), $reference('for', 'customer')]]]),
            self::field(['name' => 'others', 'kind' => 'list', 'of' => ['kind' => 'reference', 'to' => 'customer', 'on_delete' => 'clear']]),
            self::field(['name' => 'tags', 'kind' => 'list', 'of' => ['kind' => 'text']]),
        ])->fields;
        $ids = ['"1"' => '"' . self::id(1)->value . '"', '"2"' => '"' . self::id(2)->value . '"', '"3"' => '"' . self::id(3)->value . '"'];
        $gone = new ObjectKeys(new ObjectKey(new TypeName('customer'), self::id(1)), new ObjectKey(new TypeName('customer'), self::id(3)));

        // WHEN
        $left = ClearedReferences::in($fields, ObjectContentParser::parse($fields, strtr($before, $ids)), $gone);

        // THEN
        self::assertSame(strtr($after, $ids), $left->toJson());
    }

    /** @return iterable<string, array{string, string}> */
    public static function contents(): iterable
    {
        yield 'a field' => ['{"note":"x","customer":"1"}', '{"note":"x"}'];
        yield 'another object' => ['{"customer":"2","others":["2"]}', '{"customer":"2","others":["2"]}'];
        yield 'an object of another type' => ['{"customer":"3","order":"1"}', '{"order":"1"}'];
        yield 'one value of a structure' => ['{"delivery":{"city":"Lublin","to":"1"}}', '{"delivery":{"city":"Lublin"}}'];
        yield 'the only value of a structure' => ['{"note":"x","delivery":{"to":"1"}}', '{"note":"x"}'];
        yield 'entries of a list' => ['{"items":[{"for":"1"},{"name":"a","for":"3"},{"for":"2"}]}', '{"items":[{"name":"a"},{"for":"2"}]}'];
        yield 'some of the references of a list' => ['{"others":["1","2","3"],"tags":["a"]}', '{"others":["2"],"tags":["a"]}'];
        yield 'every entry of a list' => ['{"items":[{"for":"1"}],"others":["1","3"]}', '{}'];
    }

    public function testIdsCanBeLeftOutAndCut(): void
    {
        // GIVEN
        $ids = new ObjectIds(self::id(1), self::id(2), self::id(3));
        $keys = new ObjectKeys(new ObjectKey(new TypeName('customer'), self::id(1)));

        // THEN
        self::assertEquals([self::id(2), self::id(3)], iterator_to_array($ids->without(new TypeName('customer'), $keys), false));
        self::assertEquals($ids, $ids->without(new TypeName('order'), $keys));
        self::assertEquals([self::id(1), self::id(2)], iterator_to_array($ids->first(2), false));
    }

    private static function id(int $number): ObjectId
    {
        return new ObjectId(\sprintf('0195c1a2-7b3e-7f10-9c44-%012d', $number));
    }
}
