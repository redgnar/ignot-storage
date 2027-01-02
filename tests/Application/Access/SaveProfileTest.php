<?php

declare(strict_types=1);

namespace App\Tests\Application\Access;

use App\Application\Access\DeleteProfile;
use App\Application\Access\Exception\ProfileNotFound;
use App\Application\Access\GetProfile;
use App\Application\Access\SavedProfile;
use App\Domain\Access\ProfileName;
use App\Domain\Objects\Exception\UnexpectedRevision;
use App\Domain\Objects\ExpectedRevision;
use App\Domain\Objects\RevisionNumber;
use App\Tests\Application\Objects\Fake\ImmediateTransaction;
use PHPUnit\Framework\Attributes\DataProvider;

final class SaveProfileTest extends AccessTestCase
{
    public function testAProfileIsReplacedAsAWhole(): void
    {
        // WHEN
        $first = $this->save('worker', '{"description": "One.", "parameters": ["unit"], "types": {"contract": {"filter": "unit == given.unit"}, "unit": {}}}');
        $second = $this->save('worker', '{"description": "Two.", "types": {"unit": {}}}');

        // THEN
        self::assertSame([true, false], [$first->isNew, $second->isNew]);
        $profile = new GetProfile($this->profiles)(new ProfileName('worker'));
        self::assertSame('Two.', $profile->description->value);
        self::assertCount(0, iterator_to_array($profile->parameters));
        self::assertCount(1, iterator_to_array($profile->types));
    }

    public function testAProfileIsSavedOnlyOverTheOneThatWasSeen(): void
    {
        // GIVEN
        $one = '{"description": "One.", "types": {"unit": {}, "contract": {}}}';
        $two = '{"description": "Two.", "types": {"unit": {}}}';
        $number = static fn(SavedProfile $saved): int => $saved->revision->value;

        // THEN
        self::assertSame(1, $number($this->save('worker', $one, new ExpectedRevision(0))));
        // The same may be sent again, also in another order.
        self::assertSame(1, $number($this->save('worker', '{"types": {"contract": {}, "unit": {}}, "description": "One."}', new ExpectedRevision(0))));
        self::assertSame(2, $number($this->save('worker', $two, new ExpectedRevision(1))));
        self::assertSame(3, $number($this->save('worker', $one)));
        $this->expectExceptionObject(UnexpectedRevision::of(new ExpectedRevision(2), new RevisionNumber(3)));
        $this->save('worker', $two, new ExpectedRevision(2));
    }

    #[DataProvider('writingRules')]
    public function testWhatCannotBeWrittenIsNotPromised(string $rule, string ...$expected): void
    {
        // GIVEN
        $inside = static fn(string $name, bool $required = false): string => \sprintf('{"name": "%s", "kind": "text", "max_length": 9, "filterable": true, "classification": "public", "description": "A.", "required": %s}', $name, json_encode($required));
        $this->define(\sprintf('{"name": "sale", "description": "A sale.", "fields": [%s, %s, {"name": "place", "kind": "structure", "classification": "public", "description": "A.", "fields": [%s, %s]}, {"name": "rows", "kind": "list", "classification": "public", "description": "A.", "of": {"kind": "structure", "fields": [%s, %s]}}]}', $inside('number', true), $inside('note'), $inside('city', true), $inside('street'), $inside('colour'), $inside('size')));
        $save = fn(): SavedProfile => $this->save('worker', \sprintf('{"description": "A.", "types": {"sale": %s}}', $rule));

        // THEN
        if ($expected === []) {
            self::assertTrue($save()->isNew);
        } else {
            self::assertRefused(array_values($expected), $save);
        }
    }

    /** @return iterable<string, list<string>> */
    public static function writingRules(): iterable
    {
        $at = '/types/sale/may/';

        yield 'everything' => ['{"classifications": {"public": "write"}, "may": {"create": {}, "change": {"filter": "note == \'a\'"}, "delete": {}}}'];
        yield 'only deleting' => ['{"classifications": {"public": "show"}, "may": {"delete": {"filter": "note == \'a\'"}}}'];
        yield 'nothing says what may be done' => ['{"classifications": {"public": "write"}, "fields": {"note": "write", "number": "show"}, "may": {"delete": {}}}', '/types/sale/classifications/public profile.write_without_may "write"', '/types/sale/fields/note profile.write_without_may "write"'];
        yield 'a new object without what it needs' => ['{"classifications": {"public": "write"}, "fields": {"number": "show"}, "may": {"create": {}, "change": {}}}', $at . 'create profile.required_not_writable "number"'];
        yield 'an object that is there has it' => ['{"classifications": {"public": "write"}, "fields": {"number": "hide"}, "may": {"change": {}}}'];
        yield 'a structure without what it needs' => ['{"classifications": {"public": "write"}, "fields": {"place.city": "mask"}, "may": {"change": {}, "create": {}}}', $at . 'create profile.required_not_writable "place.city"', $at . 'change profile.required_not_writable "place.city"'];
        yield 'a structure in which nothing is written' => ['{"classifications": {"public": "write"}, "fields": {"place.city": "show", "place.street": "show"}, "may": {"change": {}}}'];
        yield 'a structure that is only seen' => ['{"classifications": {"public": "write"}, "fields": {"place": "show"}, "may": {"change": {}}}'];
        yield 'a structure of which a part that can be empty is hidden' => ['{"classifications": {"public": "write"}, "fields": {"place.street": "hide"}, "may": {"change": {}}}'];
        yield 'a list with a hidden part' => ['{"classifications": {"public": "write"}, "fields": {"rows.size": "hide"}, "may": {"change": {}}}', $at . 'change profile.part_not_writable "rows.size"'];
        yield 'a list that is only seen' => ['{"classifications": {"public": "write"}, "fields": {"rows": "show", "rows.size": "hide"}, "may": {"change": {}}}'];
        yield 'filters with mistakes' => ['{"classifications": {"public": "write"}, "may": {"create": {"filter": "total == 1"}, "delete": {"filter": "note == given.note"}}}', $at . 'create/filter query.unknown_field "total == 1"', $at . 'delete/filter profile.unknown_parameter "note"'];
    }

    public function testAParameterCanBeUsedByAWriteAlone(): void
    {
        self::assertTrue($this->save('worker', '{"description": "A.", "parameters": ["n"], "types": {"contract": {"classifications": {"public": "write"}, "may": {"change": {"filter": "number == given.n"}}}}}')->isNew);
    }

    public function testAnotherRightToWriteIsAnotherProfile(): void
    {
        // GIVEN
        $profile = static fn(string $may): string => \sprintf('{"description": "A.", "types": {"contract": {"classifications": {"public": "write"}, "may": %s}}}', $may);
        $revisions = [];

        // WHEN
        foreach (['{"change": {}}', '{"change": {}}', '{"change": {"filter": "number == 1"}}', '{"change": {"filter": "number == 2"}}', '{"change": {"filter": "number == 2"}, "delete": {}}'] as $may) {
            $revisions[] = $this->save('worker', $profile($may))->revision->value;
        }

        // THEN
        self::assertSame([1, 1, 2, 3, 4], $revisions);
    }

    public function testEveryNotationOfAFieldIsAccepted(): void
    {
        self::assertTrue($this->save('worker', '{"description": "A.", "types": {"contract": {"classifications": {"not_there_yet": "show", "public": "mask"}, "fields": {"unit": "show", "place.city": "mask", "place.plan": "hide", "clauses": "show", "clauses.level": "show", "tags": "show"}}}}')->isNew);
    }

    /** @param list<string> $expected */
    #[DataProvider('refused')]
    public function testWhatIsWrongIsFoundAtItsPlace(string $members, array $expected): void
    {
        // GIVEN
        $this->define('{"name": "draft", "description": "Not finished.", "fields": [{"name": "a", "kind": "text", "classification": "public", "description": "A."}]}', active: false);

        // WHEN / THEN
        self::assertRefused($expected, fn(): SavedProfile => $this->save('worker', \sprintf('{"description": "A.", %s}', $members)));
        self::assertNull($this->profiles->find(new ProfileName('worker')));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function refused(): iterable
    {
        yield 'types that are not there' => [
            '"types": {"draft": {}, "Unit": {}, "7": {}, "offer": {"fields": {"a": "show"}}, "unit": {}}',
            ['/types/draft profile.unknown_type "draft"', '/types/Unit profile.unknown_type "Unit"', '/types/7 profile.unknown_type 7', '/types/offer profile.unknown_type "offer"'],
        ];
        yield 'fields that are not there' => [
            '"types": {"contract": {"fields": {"total": "show", "place.total": "show", "unit.name": "show", "tags.value": "show", "a/b": "show", "7": "show"}}}',
            [
                '/types/contract/fields/total profile.unknown_field "total"',
                '/types/contract/fields/place.total profile.unknown_field "place.total"',
                '/types/contract/fields/unit.name profile.unknown_field "unit.name"',
                '/types/contract/fields/tags.value profile.unknown_field "tags.value"',
                '/types/contract/fields/a~1b profile.unknown_field "a\/b"',
                '/types/contract/fields/7 profile.unknown_field 7',
            ],
        ];
        yield 'more of a field than of the whole it is in' => [
            '"types": {"contract": {"classifications": {"public": "show"}, "fields": {"place": "mask", "place.city": "show", "place.plan": "mask", "clauses": "hide", "clauses.level": "mask"}}}',
            ['/types/contract/fields/place.city profile.rule_without_effect "show"', '/types/contract/fields/clauses.level profile.rule_without_effect "mask"'],
        ];
        yield 'a field of a whole nobody said anything about' => [
            '"types": {"contract": {"fields": {"place.city": "mask"}}}',
            ['/types/contract/fields/place.city profile.rule_without_effect "mask"'],
        ];
        yield 'a filter with everything wrong' => [
            '"types": {"contract": {"filter": "total == 1 and note == 1 and number == 100"}}',
            array_map(static fn(string $code): string => \sprintf('/types/contract/filter %s "total == 1 and note == 1 and number == 100"', $code), ['query.unknown_field', 'query.not_filterable', 'query.not_valid']),
        ];
        yield 'parameters that do not match the filters' => [
            '"parameters": ["unit", "city", "year"], "types": {"contract": {"filter": "unit == given.unit and number in [given.number, given.number]"}}',
            ['/types/contract/filter profile.unknown_parameter "number"', '/parameters/1 profile.unused_parameter "city"', '/parameters/2 profile.unused_parameter "year"'],
        ];
        yield 'a parameter that a filter with a mistake could use' => [
            '"parameters": ["unit"], "types": {"contract": {"filter": "unit = given.unit"}}',
            ['/types/contract/filter query.not_valid "unit = given.unit"'],
        ];
        yield 'a parameter that the filter of an unknown type could use' => [
            '"parameters": ["unit"], "types": {"offer": {"filter": "unit == given.unit"}, "unit": {}}',
            ['/types/offer profile.unknown_type "offer"'],
        ];
        yield 'an unknown type without a filter uses nothing' => [
            '"parameters": ["unit"], "types": {"offer": {}}',
            ['/types/offer profile.unknown_type "offer"', '/parameters/0 profile.unused_parameter "unit"'],
        ];
        yield 'what is wrong in itself and against its types' => [
            '"parameters": ["a", "a"], "types": {"unit": {"classifications": {"A": "show"}, "fields": {"b": "show"}}}',
            [
                '/parameters/1 profile.duplicate_parameter "a"',
                '/types/unit/classifications/A profile.classification_not_valid "A"',
                '/types/unit/fields/b profile.unknown_field "b"',
                '/parameters/0 profile.unused_parameter "a"',
                '/parameters/1 profile.unused_parameter "a"',
            ],
        ];
    }

    public function testDeletingAProfileEndsItsTokensOnly(): void
    {
        // GIVEN
        $this->save('worker', '{"description": "A.", "types": {"unit": {}}}');
        $this->save('auditor', '{"description": "A.", "types": {"unit": {}}}');
        $ended = $this->issue('{"profile": "worker", "actor": "u-17"}');
        $valid = $this->issue('{"profile": "auditor", "actor": "u-17"}');
        $delete = new DeleteProfile(new ImmediateTransaction(), $this->profiles, $this->journal);

        // WHEN
        $delete(new ProfileName('worker'));

        // THEN
        self::assertNull($this->profiles->find(new ProfileName('worker')));
        self::assertNull($this->tokens->find($ended->text->hash()));
        self::assertNotNull($this->tokens->find($valid->text->hash()));
        $this->expectExceptionObject(ProfileNotFound::named(new ProfileName('worker')));
        $delete(new ProfileName('worker'));
    }

    public function testAProfileThatIsNotThereIsNotFound(): void
    {
        // THEN
        $this->expectExceptionObject(ProfileNotFound::named(new ProfileName('worker')));

        // WHEN
        new GetProfile($this->profiles)(new ProfileName('worker'));
    }
}
