<?php

declare(strict_types=1);

namespace App\Tests\Domain\Access;

use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\PastRule;
use App\Domain\Access\ProfileName;
use App\Domain\Access\TypeRule;
use App\Domain\Access\WidenedField;
use App\Domain\Types\Change\FieldSuccession;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\MaskedField;
use App\Domain\Types\Field\MaskedPart;
use App\Domain\Types\Field\StructureField;
use App\Domain\Types\TypeName;
use App\Tests\Domain\Types\DefinitionTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** A field is written as "name:classification:kind", a text without the kind, and a structure or a list with its fields in brackets. */
final class PastRuleTest extends DefinitionTestCase
{
    private const array RULES = ['open' => 'show', 'part' => 'mask', 'shut' => 'hide'];

    /**
     * @param array<string, string|null> $became
     * @param array<string, string> $rules for single fields
     * @param string|null $seen what is seen, "~" before a masked one, and "-" after one of which the mask leaves nothing
     */
    #[DataProvider('migrated')]
    public function testOfAFormerFieldTheStricterRuleCounts(string $then, array $became, string $now, array $rules, ?string $seen): void
    {
        // WHEN
        $fields = new PastRule(self::rule($rules), self::fields($now))->before(self::fields($then), self::succession($became));

        // THEN
        self::assertSame($seen, $fields === null ? null : self::text($fields));
    }

    /** @return iterable<string, array{string, array<string, string|null>, string, array<string, string>, string|null}> */
    public static function migrated(): iterable
    {
        yield 'nothing changed' => ['a:open b:part c:shut', [], 'a:open b:part c:shut', [], 'a ~b'];
        yield 'opened' => ['a:shut b:part c:open', [], 'a:open b:open c:open', [], '~b c'];
        yield 'closed' => ['a:open b:open c:open', [], 'a:shut b:part c:open', [], '~b c'];
        yield 'renamed' => ['a:open b:open c:open d:open', ['a' => 'x', 'b' => 'y', 'c' => 'z'], 'x:open y:part z:shut d:open', [], 'a ~b d'];
        yield 'a rule for the new name, and none for the classification then' => ['a:shut b:open', ['a' => 'x'], 'x:shut b:open', ['x' => 'show'], 'a b'];
        yield 'a stricter rule for the new name' => ['a:open b:open', ['a' => 'x'], 'x:open b:open', ['x' => 'mask'], '~a b'];
        yield 'a former name that is that of another field now' => ['a:open b:open', ['a' => 'b', 'b' => 'a'], 'a:open b:open', ['a' => 'hide'], null];
        yield 'a former name of another field, of which more is seen' => ['a:shut b:open', ['a' => 'x'], 'x:shut a:open b:open', ['a' => 'show'], 'b'];
        yield 'gone, while something else is masked' => ['a:open b:open', ['a' => null], 'b:open c:part', [], 'b'];
        yield 'gone, while something else is hidden' => ['a:open b:open', ['a' => null], 'b:open c:shut', [], 'b'];
        yield 'gone, while everything is seen' => ['a:open b:open c:part d:shut', ['a' => null, 'c' => null, 'd' => null], 'b:open', [], 'a b ~c'];
        yield 'gone, though nobody said so' => ['a:open b:open', [], 'b:open c:shut', [], 'b'];
        yield 'into a structure that is masked' => ['a:open b:open', ['a' => 's.x'], 's:part[x:open] b:open', [], '~a- b'];
        yield 'into a structure that is hidden' => ['a:open b:open', ['a' => 's.x'], 's:shut[x:open] b:open', [], 'b'];
        yield 'masked in a structure that is seen' => ['a:open b:open', ['a' => 's.x'], 's:open[x:part] b:open', [], '~a b'];
        yield 'out of a structure that is hidden now' => ['s:open[x:open y:open] b:open', ['s.x' => 'a'], 's:shut[y:open] a:open b:open', [], 'b'];
        yield 'out of a structure that is gone' => ['s:open[x:open] b:open', ['s' => null, 's.x' => 'a'], 'a:open b:open c:shut', [], 'b'];
        yield 'out of a structure that is gone, while everything is seen' => ['s:open[x:open] b:open', ['s' => null, 's.x' => 'a'], 'a:open b:open', [], 's[x] b'];
        yield 'within a structure' => ['s:open[x:open y:open z:open]', ['s.x' => 's.a'], 's:open[a:shut y:open z:part]', [], 's[y ~z]'];
        yield 'nothing within a list' => ['s*:open[x:open]', ['s.x' => 's.a'], 's*:open[a:shut] b:open', [], null];
        yield 'a structure under another name' => ['s:open[x:open]', ['s' => 't', 's.x' => 't.x'], 't:open[x:open]', ['t.x' => 'mask'], 's[~x]'];
        yield 'masks of two kinds' => ['a:part b:open c:part', [], 'a:part:date b:part:date c:open:date', [], '~a- ~b- ~c'];
        yield 'nothing at all' => ['a:shut', [], 'a:open', [], null];
    }

    /**
     * @param array<string, string> $rules
     */
    #[DataProvider('changedInPlace')]
    public function testWithinAMajorVersionThePresentFieldsAreSeen(string $then, string $now, array $rules, ?string $seen): void
    {
        // WHEN
        $fields = new PastRule(self::rule($rules), self::fields($now))->since(self::fields($then));

        // THEN
        self::assertSame($seen, $fields === null ? null : self::text($fields));
    }

    /** @return iterable<string, array{string, string, array<string, string>, string|null}> */
    public static function changedInPlace(): iterable
    {
        yield 'added' => ['a:open', 'a:open b:open c:part d:shut', [], 'a b ~c'];
        yield 'opened' => ['a:shut b:part c:open', 'a:open b:open c:open', [], '~b c'];
        yield 'closed' => ['a:open b:open c:open', 'a:shut b:part c:open', [], '~b c'];
        yield 'within' => ['s:open[x:shut y:open] t:part[x:open]', 's:open[x:open y:open z:open] t:open[x:open]', [], 's[y z] ~t[x]'];
        yield 'with a rule of its own' => ['a:shut b:open', 'a:shut b:open', ['a' => 'show', 'b' => 'mask'], 'a ~b'];
        yield 'nothing' => ['a:shut', 'a:open', [], null];
    }

    public function testWhatIsSeenBesideWhatWasSeenBeforeIsNamed(): void
    {
        // GIVEN
        $former = self::fields('a:shut b:open c:part d:open s:shut[x:open] t:open[x:shut] e:open');
        $new = self::fields('b:shut c:open d:part s:open[x:open] t:open[x:open y:open] x:open n:open m:part h:shut');

        // WHEN
        $widened = self::rule([])->widenedBy($former, self::succession(['a' => 'x', 'e' => null]), $new);

        // THEN
        self::assertSame(
            ['c mask show', 's hide show', 's.x hide show', 't.x hide show', 't.y hide show', 'x hide show', 'n hide show', 'm hide mask'],
            array_map(static fn(WidenedField $one): string => \sprintf('%s %s %s', $one->field->value, $one->before->visibility->value, $one->now->visibility->value), iterator_to_array($widened)),
        );
        self::assertCount(8, $widened);
        self::assertCount(0, self::rule([])->widenedBy($new, new FieldSuccession(), $new));
    }

    public function testWhatAMaskLeavesNowAndDidNotLeaveBeforeIsNamed(): void
    {
        // GIVEN
        $former = self::fields('a:part:date b:part:integer c:part d:part e:part s:part[x:part y:part] t:part[x:part]');
        $new = self::fields('a:part b:part c:part:date d:part:integer e:part n:part x:part s:open[y:part] t:part[x:part:date]');

        // WHEN
        $widened = self::rule([])->widenedBy($former, self::succession(['s.x' => 'x']), $new);

        // THEN
        self::assertSame(
            ['a mask Year mask LastCharacters', 'b mask Nothing mask LastCharacters', 'c mask LastCharacters mask Year', 'n hide Nothing mask LastCharacters', 'x mask Nothing mask LastCharacters', 's mask Nothing show Nothing', 's.y mask Nothing mask LastCharacters'],
            array_map(static fn(WidenedField $one): string => \sprintf('%s %s %s %s %s', $one->field->value, $one->before->visibility->value, $one->before->masked->name, $one->now->visibility->value, $one->now->masked->name), iterator_to_array($widened)),
        );
    }

    /** @param array<string, string> $rules */
    private static function rule(array $rules): TypeRule
    {
        $document = json_encode(['description' => 'A.', 'types' => ['customer' => ['classifications' => self::RULES, 'fields' => (object) $rules]]], \JSON_THROW_ON_ERROR);

        return new AccessDocuments()->profile($document)->named(new ProfileName('reader'))->types->of(new TypeName('customer')) ?? self::fail('There is no rule.');
    }

    /** @param array<string, string|null> $became */
    private static function succession(array $became): FieldSuccession
    {
        return new FieldSuccession(array_map(static fn(?string $path): ?FieldPath => $path === null ? null : new FieldPath($path), $became));
    }

    private static function fields(string $text): Fields
    {
        return self::parse(self::described($text))->fields;
    }

    /** @return list<\stdClass> */
    private static function described(string $text): array
    {
        preg_match_all('/([a-z]+)(\*?):([a-z]+)(?::([a-z]+))?(?:\[([^]]*)\])?/', $text, $found, \PREG_SET_ORDER | \PREG_UNMATCHED_AS_NULL);

        return array_map(static function (array $one): \stdClass {
            $structure = $one[5] === null ? null : ['kind' => 'structure', 'fields' => self::described($one[5])];
            $kind = $structure === null ? ['kind' => $one[4] ?? 'text'] : ($one[2] === '*' ? ['kind' => 'list', 'of' => $structure] : $structure);

            return self::field(['name' => $one[1], 'classification' => $one[3]] + $kind);
        }, $found);
    }

    private static function text(Fields $fields): string
    {
        return implode(' ', array_map(static function (Field $field): string {
            $whole = $field instanceof MaskedField ? $field->field : $field;
            $structure = $whole instanceof ListField ? $whole->of : $whole;

            return ($field instanceof MaskedField ? '~' : '') . $field->name->value
                . ($structure instanceof StructureField ? '[' . self::text($structure->fields) . ']' : ($field instanceof MaskedField && $field->shows() === MaskedPart::Nothing ? '-' : ''));
        }, iterator_to_array($fields)));
    }
}
