<?php

declare(strict_types=1);

namespace App\Tests\Domain\Access;

use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\GivenValue;
use App\Domain\Access\GivenValues;
use App\Domain\Access\ParameterName;
use App\Domain\Access\Profile;
use App\Domain\Access\ProfileName;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\MaskedField;
use App\Domain\Types\Field\StructureField;
use App\Domain\Types\TypeName;
use App\Tests\Domain\Types\DefinitionTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

final class WhatAProfileShowsTest extends DefinitionTestCase
{
    /**
     * The fields are a plain one, a structure and a list of structures of their own classifications, and a list of texts.
     *
     * @param string|null $shown what is seen of them: "~" is before a masked one, and "!" after one that has to have a value
     */
    #[DataProvider('rules')]
    public function testWhatIsHiddenIsNotThereAndWhatIsMaskedIsWrapped(string $rule, ?string $shown): void
    {
        // GIVEN
        $inside = static fn(string $classification): array => [self::field(['name' => 'note', 'classification' => $classification, 'required' => true]), self::field(['name' => 'colour', 'classification' => 'plain'])];
        $fields = self::parse([
            self::field(['name' => 'name', 'classification' => 'plain']),
            self::field(['name' => 'seat', 'classification' => 'whole', 'kind' => 'structure', 'required' => true, 'fields' => $inside('part')]),
            self::field(['name' => 'phones', 'classification' => 'whole', 'kind' => 'list', 'required' => true, 'of' => ['kind' => 'structure', 'fields' => $inside('entry')]]),
            self::field(['name' => 'tags', 'classification' => 'tag', 'kind' => 'list', 'of' => ['kind' => 'text']]),
        ])->fields;

        // WHEN
        $found = self::profile(\sprintf('{"description": "A.", "types": {"customer": %s}}', $rule))->types->of(new TypeName('customer'))?->shown($fields);

        // THEN
        self::assertSame($shown, $found === null ? null : self::text($found));
    }

    /** @return iterable<string, array{string, string|null}> */
    public static function rules(): iterable
    {
        $show = ['plain' => 'show', 'whole' => 'show', 'part' => 'show', 'entry' => 'show', 'tag' => 'show'];
        $rule = static fn(array $classifications, array $fields = []): string => json_encode(['classifications' => (object) $classifications, 'fields' => (object) $fields], \JSON_THROW_ON_ERROR);

        yield 'everything' => [$rule($show), 'name seat!(note! colour) phones!(note! colour) tags'];
        yield 'what can be written is seen' => [$rule(['plain' => 'write', 'whole' => 'write', 'part' => 'write', 'entry' => 'write', 'tag' => 'write']), 'name seat!(note! colour) phones!(note! colour) tags'];
        yield 'nothing' => ['{}', null];
        yield 'the last thing inside of the last' => [$rule([], ['seat' => 'show']), null];
        yield 'a plain classification is hidden' => [$rule(['plain' => 'hide'] + $show), 'seat!(note!) phones!(note!) tags'];
        yield 'a plain classification has no rule' => [$rule(array_diff_key($show, ['plain' => true])), 'seat!(note!) phones!(note!) tags'];
        yield 'a plain classification is masked' => [$rule(['plain' => 'mask'] + $show), '~name seat!(note! ~colour) phones!(note! ~colour) tags'];
        yield 'the wholes are hidden' => [$rule(['whole' => 'hide'] + $show), 'name tags'];
        yield 'the wholes are masked' => [$rule(['whole' => 'mask'] + $show), 'name ~seat!(note! colour) ~phones!(note! colour) tags'];
        yield 'a part that is required is hidden' => [$rule(['part' => 'hide'] + $show), 'name seat(colour) phones!(note! colour) tags'];
        yield 'that of an entry is' => [$rule(['entry' => 'hide'] + $show), 'name seat!(note! colour) phones(colour) tags'];
        yield 'a part that is required is masked' => [$rule(['part' => 'mask'] + $show), 'name seat!(~note! colour) phones!(note! colour) tags'];
        yield 'a list of texts is masked' => [$rule(['tag' => 'mask'] + $show), 'name seat!(note! colour) phones!(note! colour) ~tags'];
        yield 'a list of texts is hidden' => [$rule(['tag' => 'hide'] + $show), 'name seat!(note! colour) phones!(note! colour)'];
        yield 'single fields' => [$rule($show, ['name' => 'hide', 'seat.colour' => 'mask', 'phones.colour' => 'hide', 'tags' => 'mask']), 'seat!(note! ~colour) phones!(note!) ~tags'];
        yield 'everything in a structure is hidden' => [$rule($show, ['seat.note' => 'hide', 'seat.colour' => 'hide']), 'name phones!(note! colour) tags'];
        yield 'everything in a list is hidden' => [$rule($show, ['phones.note' => 'hide', 'phones.colour' => 'hide']), 'name seat!(note! colour) tags'];
        yield 'a part is hidden in what is masked' => [$rule(['whole' => 'mask', 'part' => 'hide'] + $show), 'name ~seat(colour) ~phones!(note! colour) tags'];
        yield 'a field is shown whatever its classification says' => [$rule(['plain' => 'hide', 'part' => 'mask'] + $show, ['name' => 'show', 'seat.note' => 'show']), 'name seat!(note!) phones!(note!) tags'];
        yield 'a rule is about a field that is not there' => [$rule($show, ['gone' => 'hide']), 'name seat!(note! colour) phones!(note! colour) tags'];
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

    private static function text(Fields $fields): string
    {
        return implode(' ', array_map(static function (Field $field): string {
            $whole = $field instanceof MaskedField ? $field->field : $field;
            $structure = $whole instanceof ListField ? $whole->of : $whole;

            return ($field instanceof MaskedField ? '~' : '') . $field->name->value . ($field->required ? '!' : '') . ($structure instanceof StructureField ? '(' . self::text($structure->fields) . ')' : '');
        }, iterator_to_array($fields)));
    }

    private static function profile(string $document): Profile
    {
        return new AccessDocuments()->profile($document)->named(new ProfileName('reader'));
    }
}
