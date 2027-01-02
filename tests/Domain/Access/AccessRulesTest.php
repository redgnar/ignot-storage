<?php

declare(strict_types=1);

namespace App\Tests\Domain\Access;

use App\Domain\Access\ClassificationRule;
use App\Domain\Access\ClassificationRules;
use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\FieldRule;
use App\Domain\Access\FieldRules;
use App\Domain\Access\GivenValue;
use App\Domain\Access\GivenValues;
use App\Domain\Access\ParameterName;
use App\Domain\Access\ParameterNames;
use App\Domain\Access\ProfileName;
use App\Domain\Access\Profiles;
use App\Domain\Access\RowFilter;
use App\Domain\Access\SeenPart;
use App\Domain\Access\TypeRule;
use App\Domain\Access\TypeRules;
use App\Domain\Access\Visibility;
use App\Domain\Access\WidenedField;
use App\Domain\Access\WidenedFields;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\Classification;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\TypeName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AccessRulesTest extends TestCase
{
    /** @param callable(): object $build */
    #[DataProvider('refused')]
    public function testWhatNamesAThingTwiceOrSaysNothingIsRefused(callable $build, string $message): void
    {
        // THEN
        $this->expectExceptionObject(new ValueNotValid($message));

        // WHEN
        $build();
    }

    /** @return iterable<string, array{callable(): object, string}> */
    public static function refused(): iterable
    {
        yield 'a parameter' => [static fn(): ParameterNames => new ParameterNames(new ParameterName('a'), new ParameterName('a')), 'Two parameters have the same name.'];
        yield 'a value' => [static fn(): GivenValues => new GivenValues(new GivenValue(new ParameterName('a'), 1), new GivenValue(new ParameterName('a'), 2)), 'A parameter is given one value.'];
        yield 'a classification' => [static fn(): ClassificationRules => new ClassificationRules(new ClassificationRule(new Classification('a'), Visibility::Show), new ClassificationRule(new Classification('a'), Visibility::Hide)), 'A classification has one rule.'];
        yield 'a field' => [static fn(): FieldRules => new FieldRules(new FieldRule(new FieldPath('a'), Visibility::Show), new FieldRule(new FieldPath('a'), Visibility::Hide)), 'A field has one rule.'];
        yield 'a type' => [static fn(): TypeRules => new TypeRules(null, self::rule('a'), self::rule('a')), 'A profile has rules for at least one type, and one for each.'];
        yield 'no type' => [static fn(): TypeRules => new TypeRules(null), 'A profile has rules for at least one type, and one for each.'];
        yield 'a blank filter' => [static fn(): RowFilter => new RowFilter(" \n"), 'A filter of a profile says something. Without a condition, there is no filter.'];
    }

    /** @param callable(): \Traversable<mixed> $build */
    #[DataProvider('collections')]
    public function testACollectionIsAListWhateverItWasBuiltFrom(callable $build): void
    {
        self::assertSame([0], array_keys(iterator_to_array($build())));
    }

    /** @return iterable<string, array{callable(): \Traversable<mixed>}> */
    public static function collections(): iterable
    {
        yield 'parameters' => [static fn(): ParameterNames => new ParameterNames(...['x' => new ParameterName('a')])];
        yield 'profiles' => [static fn(): Profiles => new Profiles(...['x' => new AccessDocuments()->profile('{"description": "A.", "types": {"unit": {}}}')->named(new ProfileName('a'))])];
        yield 'widened fields' => [static fn(): WidenedFields => new WidenedFields(...['x' => new WidenedField(new FieldPath('a'), new SeenPart(Visibility::Hide), new SeenPart(Visibility::Show))])];
        yield 'values' => [static fn(): GivenValues => new GivenValues(...['x' => new GivenValue(new ParameterName('a'), 1)])];
        yield 'classifications' => [static fn(): ClassificationRules => new ClassificationRules(...['x' => new ClassificationRule(new Classification('a'), Visibility::Show)])];
        yield 'fields' => [static fn(): FieldRules => new FieldRules(...['x' => new FieldRule(new FieldPath('a'), Visibility::Show)])];
        yield 'types' => [static fn(): TypeRules => new TypeRules(null, ...['x' => self::rule('a')])];
    }

    public function testARuleIsFoundByItsType(): void
    {
        // GIVEN
        $rules = new TypeRules(null, self::rule('a'), self::rule('b'));

        // THEN
        self::assertSame('b', $rules->of(new TypeName('b'))?->type->value);
        self::assertNull($rules->of(new TypeName('c')));
    }

    private static function rule(string $type): TypeRule
    {
        return new TypeRule(new TypeName($type), null, new ClassificationRules(), new FieldRules(), new MajorVersion(1));
    }
}
