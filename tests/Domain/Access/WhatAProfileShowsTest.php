<?php

declare(strict_types=1);

namespace App\Tests\Domain\Access;

use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\GivenValue;
use App\Domain\Access\GivenValues;
use App\Domain\Access\ParameterName;
use App\Domain\Access\Profile;
use App\Domain\Access\ProfileName;
use App\Domain\Types\TypeName;
use App\Tests\Domain\Types\DefinitionTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

final class WhatAProfileShowsTest extends DefinitionTestCase
{
    /** The fields are a plain one, a structure and a list of structures of their own classifications, and a list of texts. */
    #[DataProvider('rules')]
    public function testARuleShowsAllOnlyWhenNothingIsMaskedHiddenOrForgotten(string $rule, bool $all): void
    {
        // GIVEN
        $inside = static fn(string $classification): array => [self::field(['name' => 'note', 'classification' => $classification])];
        $fields = self::parse([
            self::field(['name' => 'name', 'classification' => 'plain']),
            self::field(['name' => 'seat', 'classification' => 'whole', 'kind' => 'structure', 'fields' => $inside('part')]),
            self::field(['name' => 'phones', 'classification' => 'whole', 'kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => $inside('entry')]]),
            self::field(['name' => 'tags', 'classification' => 'tag', 'kind' => 'list', 'of' => ['kind' => 'text']]),
        ])->fields;

        // THEN
        self::assertSame($all, self::profile(\sprintf('{"description": "A.", "types": {"customer": %s}}', $rule))->types->of(new TypeName('customer'))?->showsAll($fields));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function rules(): iterable
    {
        $shown = ['plain' => 'show', 'whole' => 'show', 'part' => 'show', 'entry' => 'show', 'tag' => 'show'];
        $rule = static fn(array $classifications, array $fields = []): string => json_encode(['classifications' => (object) $classifications, 'fields' => (object) $fields], \JSON_THROW_ON_ERROR);

        yield 'everything' => [$rule($shown), true];
        yield 'nothing' => ['{}', false];

        foreach (array_keys($shown) as $classification) {
            yield $classification . ' has no rule' => [$rule(array_diff_key($shown, [$classification => true])), false];
            yield $classification . ' is masked' => [$rule([$classification => 'mask'] + $shown), false];
            yield $classification . ' is hidden' => [$rule([$classification => 'hide'] + $shown), false];
        }

        yield 'a field is hidden' => [$rule($shown, ['name' => 'hide']), false];
        yield 'a field of a structure is masked' => [$rule($shown, ['seat.note' => 'mask']), false];
        yield 'a field of a list is masked' => [$rule($shown, ['phones.note' => 'mask']), false];
        yield 'a field is shown whatever its classification says' => [$rule(['plain' => 'hide', 'part' => 'mask'] + $shown, ['name' => 'show', 'seat.note' => 'show']), true];
        yield 'a rule is about a field that is not there' => [$rule($shown, ['name' => 'show', 'gone' => 'hide']), true];
    }

    /** @param list<string> $given */
    #[TestWith([['a', 'b'], true])]
    #[TestWith([['a', 'b', 'c'], true])]
    #[TestWith([['a', 'c'], false])]
    #[TestWith([[], false])]
    public function testAProfileIsFilledOnlyByAValueForEachOfItsParameters(array $given, bool $filled): void
    {
        // GIVEN
        $profile = self::profile('{"description": "A.", "parameters": ["a", "b"], "types": {"customer": {"filter": "x == given.a or x == given.b"}}}');
        $values = new GivenValues(...array_map(static fn(string $name): GivenValue => new GivenValue(new ParameterName($name), 0), $given));

        // THEN
        self::assertSame($filled, $profile->isFilledBy($values));
        self::assertSame(\in_array('b', $given, true) ? 0 : null, $values->of(new ParameterName('b'))?->value);
    }

    private static function profile(string $document): Profile
    {
        return new AccessDocuments()->profile($document)->named(new ProfileName('reader'));
    }
}
