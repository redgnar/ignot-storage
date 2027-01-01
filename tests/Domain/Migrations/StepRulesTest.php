<?php

declare(strict_types=1);

namespace App\Tests\Domain\Migrations;

use App\Domain\Migrations\Exception\MigrationNotValid;
use App\Domain\Types\Field\FieldPath;
use PHPUnit\Framework\Attributes\DataProvider;

/** @phpstan-import-type Described from MigrationTestCase */
final class StepRulesTest extends MigrationTestCase
{
    /**
     * @param array<string, Described> $former
     * @param array<string, Described> $new
     * @param list<array<string, array<string, string>>> $steps
     */
    #[DataProvider('accepted')]
    public function testEveryDifferenceHasItsStep(array $former, array $new, array $steps): void
    {
        self::assertSame([], self::refusal($former, $new, $steps));

        // Without any of its steps it is refused.
        foreach (array_keys($steps) as $index) {
            self::assertNotSame([], self::refusal($former, $new, array_values(array_diff_key($steps, [$index => true]))), \sprintf('Step %d is not needed.', $index));
        }
    }

    /** @return iterable<string, array{array<string, Described>, array<string, Described>, list<array<string, array<string, string>>>}> */
    public static function accepted(): iterable
    {
        $a = self::TEXT;
        $integer = ['kind' => 'integer'];
        $owner = ['kind' => 'reference', 'to' => 'unit'] + self::REQUIRED;

        yield 'a field that goes' => [['a' => $a, 'b' => $a], ['a' => $a], [['remove' => ['field' => 'b']]]];
        yield 'a structure that goes' => [['a' => $a, 'p' => self::place(['x' => $a])], ['a' => $a], [['remove' => ['field' => 'p']]]];
        yield 'a field that goes from a structure' => [['p' => self::place(['x' => $a, 'y' => $a])], ['p' => self::place(['x' => $a])], [['remove' => ['field' => 'p.y']]]];
        yield 'a field that goes from a list' => [['r' => self::rows(['x' => $a, 'y' => $a])], ['r' => self::rows(['x' => $a])], [['remove' => ['field' => 'r.y']]]];
        yield 'another name' => [['a' => $a], ['b' => $a], [['rename' => ['from' => 'a', 'to' => 'b']]]];
        yield 'two that change names' => [['a' => $a, 'b' => $integer], ['a' => $integer, 'b' => $a], [['rename' => ['from' => 'a', 'to' => 'b']], ['rename' => ['from' => 'b', 'to' => 'a']]]];
        yield 'the name of one that goes' => [['a' => $a, 'b' => $a], ['b' => $a], [['remove' => ['field' => 'b']], ['rename' => ['from' => 'a', 'to' => 'b']]]];
        yield 'another name in a structure' => [['p' => self::place(['x' => $a])], ['p' => self::place(['y' => $a])], [['rename' => ['from' => 'p.x', 'to' => 'p.y']]]];
        yield 'another name in a list' => [['r' => self::rows(['x' => $a])], ['r' => self::rows(['y' => $a])], [['rename' => ['from' => 'r.x', 'to' => 'r.y']]]];
        yield 'another name of a structure' => [['p' => self::place(['x' => $a])], ['q' => self::place(['x' => $a])], [['rename' => ['from' => 'p', 'to' => 'q']]]];
        yield 'another name of a structure and of a field in it' => [['p' => self::place(['x' => $a, 'z' => $a])], ['q' => self::place(['y' => $a, 'z' => $a])], [['rename' => ['from' => 'p.x', 'to' => 'q.y']], ['rename' => ['from' => 'p', 'to' => 'q']]]];
        yield 'another name of a list, with a field that goes' => [['r' => self::rows(['x' => $a, 'y' => $a])], ['s' => self::rows(['x' => $a])], [['rename' => ['from' => 'r', 'to' => 's']], ['remove' => ['field' => 'r.y']]]];
        yield 'into a structure' => [['a' => $a, 'p' => self::place(['x' => $a])], ['p' => self::place(['x' => $a, 'a' => $a])], [['move' => ['from' => 'a', 'to' => 'p.a']]]];
        yield 'into a new structure' => [['a' => $a], ['p' => self::place(['b' => $a])], [['move' => ['from' => 'a', 'to' => 'p.b']]]];
        yield 'into a new structure, as another kind' => [['a' => $a], ['p' => self::place(['c' => $a, 'b' => $integer])], [['move' => ['from' => 'a', 'to' => 'p.b']], ['cast' => ['field' => 'p.b', 'on_error' => 'null']]]];
        yield 'out of a structure that goes' => [['p' => self::place(['x' => $a + self::REQUIRED, 'y' => $a])], ['x' => $a + self::REQUIRED], [['move' => ['from' => 'p.x', 'to' => 'x']], ['remove' => ['field' => 'p']]]];
        yield 'from one structure to another' => [['p' => self::place(['x' => $a, 'y' => $a]), 'q' => self::place(['z' => $a])], ['p' => self::place(['x' => $a]), 'q' => self::place(['z' => $a, 'y' => $a])], [['move' => ['from' => 'p.y', 'to' => 'q.y']]]];
        yield 'a new field that is required' => [['a' => $a], ['a' => $a, 'b' => $integer + self::REQUIRED], [['set' => ['field' => 'b', 'value' => '1']]]];
        yield 'a new field that is required in a list' => [['r' => self::rows(['x' => $a])], ['r' => self::rows(['x' => $a, 'y' => $a + self::REQUIRED])], [['set' => ['field' => 'r.y', 'value' => 'old.r.x']]]];
        yield 'a new structure that is required' => [['a' => $a], ['a' => $a, 'p' => self::place(['x' => $a + self::REQUIRED, 'y' => $a], self::REQUIRED)], [['set' => ['field' => 'p.x', 'value' => '"x"']]]];
        yield 'required' => [['a' => $a], ['a' => $a + self::REQUIRED], [['cast' => ['field' => 'a']]]];
        yield 'required, with a value for those without' => [['a' => $a], ['a' => $a + self::REQUIRED], [['set' => ['field' => 'a', 'value' => 'old.a ?? "-"']]]];
        yield 'a structure that is required' => [['p' => self::place(['x' => $a])], ['p' => self::place(['x' => $a], self::REQUIRED)], [['cast' => ['field' => 'p']]]];
        yield 'a structure that is required, with a value for those without' => [['p' => self::place(['x' => $a, 'y' => $a])], ['p' => self::place(['x' => $a, 'y' => $a], self::REQUIRED)], [['set' => ['field' => 'p.x', 'value' => 'old.p.x ?? "-"']]]];
        yield 'a shorter text' => [['a' => $a], ['a' => $a + ['max_length' => 5]], [['cast' => ['field' => 'a', 'on_error' => 'null']]]];
        yield 'a shorter text that is cut' => [['a' => $a], ['a' => $a + ['max_length' => 5]], [['set' => ['field' => 'a', 'value' => 'substring(old.a, 0, 5)']]]];
        yield 'an option that goes' => [['a' => ['kind' => 'choice', 'options' => ['x', 'y']]], ['a' => ['kind' => 'choice', 'options' => ['x']]], [['cast' => ['field' => 'a', 'on_error' => 'null']]]];
        yield 'an option that goes from a list' => [['a' => ['kind' => 'list', 'of' => ['kind' => 'choice', 'options' => ['x', 'y']]]], ['a' => ['kind' => 'list', 'of' => ['kind' => 'choice', 'options' => ['x']]]], [['cast' => ['field' => 'a', 'on_error' => 'null']]]];
        yield 'fewer items' => [['a' => ['kind' => 'list', 'max_items' => 3, 'of' => $a]], ['a' => ['kind' => 'list', 'max_items' => 2, 'of' => $a]], [['cast' => ['field' => 'a']]]];
        yield 'another scale' => [['a' => ['kind' => 'decimal', 'precision' => 5, 'scale' => 3]], ['a' => ['kind' => 'decimal', 'precision' => 5, 'scale' => 2]], [['set' => ['field' => 'a', 'value' => 'round(old.a, 2)']]]];
        yield 'smaller files' => [['a' => ['kind' => 'file', 'max_size' => 9]], ['a' => ['kind' => 'file', 'max_size' => 8]], [['cast' => ['field' => 'a']]]];
        yield 'deleted with another object from now on' => [['o' => $owner], ['o' => $owner + ['on_delete' => 'cascade']], [['cast' => ['field' => 'o']]]];
        yield 'another kind' => [['a' => $a], ['a' => $integer], [['cast' => ['field' => 'a']]]];
        yield 'another kind in a structure that is required now' => [['p' => self::place(['x' => $a])], ['p' => self::place(['x' => $integer + self::REQUIRED])], [['cast' => ['field' => 'p.x', 'on_error' => 'reject']]]];
        yield 'one value becomes a list' => [['a' => $a], ['a' => ['kind' => 'list', 'of' => $a] + self::REQUIRED], [['cast' => ['field' => 'a']]]];
        yield 'an optional field that gets a value' => [['a' => $a], ['a' => $a, 'b' => $a], [['set' => ['field' => 'b', 'value' => 'old.a']]]];
    }

    public function testAnOptionalFieldOfANewStructureCanGetAValue(): void
    {
        self::assertSame([], self::refusal(['a' => self::TEXT], ['a' => self::TEXT, 'p' => ['kind' => 'structure', 'fields' => ['x' => self::TEXT, 'y' => self::TEXT]]], [['set' => ['field' => 'p.x', 'value' => 'old.a']]]));
    }

    /**
     * @param array<string, Described> $former
     * @param array<string, Described> $new
     * @param list<array<string, array<string, string>>> $steps
     * @param array<string, string> $expected
     */
    #[DataProvider('refused')]
    public function testWhatIsWrongIsSaidWhereItIs(array $former, array $new, array $steps, array $expected): void
    {
        self::assertSame($expected, self::refusal($former, $new, $steps));
    }

    /** @return iterable<string, array{array<string, Described>, array<string, Described>, list<array<string, array<string, string>>>, array<string, string>}> */
    public static function refused(): iterable
    {
        $a = self::TEXT;
        $integer = ['kind' => 'integer'];
        $unit = ['kind' => 'reference', 'to' => 'unit'];
        $file = ['kind' => 'file'];
        $notList = 'Every entry of a list has its own values, so a field cannot come into a list or leave it.';
        $never = static fn(string $field): string => \sprintf('Values of "%s" cannot become ones of this kind. Give the field another name, compute it with "set", and remove the former one.', $field);

        yield 'nothing to do' => [['a' => $a], ['a' => $a, 'b' => $a], [], ['/definition migration.not_needed' => 'Nothing here needs a migration. The definition of the type can be changed in place.']];
        yield 'fields that are not there' => [['a' => $a], ['b' => $a], [['rename' => ['from' => 'b', 'to' => 'a']], ['remove' => ['field' => 'c']], ['set' => ['field' => 'a', 'value' => '"x"']], ['cast' => ['field' => 'p.x']], ['move' => ['from' => 'x', 'to' => 'b']]], [
            '/steps/0/rename/from migration.unknown_field' => 'The former definition has no field "b".',
            '/steps/0/rename/to migration.unknown_field' => 'The new definition has no field "a".',
            '/steps/1/remove/field migration.unknown_field' => 'The former definition has no field "c".',
            '/steps/2/set/field migration.contradiction' => 'Another step gives "a" its values already.',
            '/steps/2/set/field migration.unknown_field' => 'The new definition has no field "a".',
            '/steps/3/cast/field migration.unknown_field' => 'The new definition has no field "p.x".',
            '/steps/4/move/from migration.unknown_field' => 'The former definition has no field "x".',
        ]];
        yield 'steps that contradict each other' => [['a' => $a, 'b' => $a], ['c' => $integer, 'd' => $a], [
            ['rename' => ['from' => 'a', 'to' => 'c']],
            ['rename' => ['from' => 'a', 'to' => 'd']],
            ['rename' => ['from' => 'b', 'to' => 'c']],
            ['remove' => ['field' => 'b']],
            ['cast' => ['field' => 'c']],
            ['cast' => ['field' => 'c']],
            ['set' => ['field' => 'c', 'value' => '1']],
        ], [
            '/steps/1/rename/from migration.contradiction' => 'Another step takes the values of "a" already.',
            '/steps/2/rename/to migration.contradiction' => 'Another step gives "c" its values already.',
            '/steps/3/remove/field migration.contradiction' => 'Another step takes the values of "b" already.',
            '/steps/5/cast/field migration.contradiction' => 'Another step casts "c" already.',
            '/steps/6/set/field migration.contradiction' => 'Another step gives "c" its values already.',
            '/steps/4/cast/field migration.contradiction' => 'Another step computes "c", so there is nothing to cast.',
        ]];
        yield 'a move that is a new name, and the other way round' => [['a' => $a, 'b' => $a, 'p' => self::place(['x' => $a, 'y' => $a])], ['c' => $a, 'p' => self::place(['x' => $a, 'z' => $a, 'b' => $a])], [['move' => ['from' => 'a', 'to' => 'c']], ['rename' => ['from' => 'b', 'to' => 'p.b']], ['move' => ['from' => 'p.y', 'to' => 'p.z']]], [
            '/steps/0/move migration.other_place' => 'The field stays in its place. Use "rename".',
            '/steps/1/rename migration.other_place' => 'The field gets another place. Use "move".',
            '/steps/2/move migration.other_place' => 'The field stays in its place. Use "rename".',
        ]];
        yield 'out of a structure under the name of a move' => [['p' => self::place(['x' => $a, 'y' => $a])], ['x' => $a, 'p' => self::place(['y' => $a])], [['rename' => ['from' => 'p.x', 'to' => 'x']]], ['/steps/0/rename migration.other_place' => 'The field gets another place. Use "move".']];
        yield 'a new name that is the former one' => [['a' => $a, 'p' => self::place(['x' => $a])], ['a' => $a, 'q' => self::place(['x' => $a])], [['rename' => ['from' => 'a', 'to' => 'a']], ['rename' => ['from' => 'p', 'to' => 'q']], ['rename' => ['from' => 'p.x', 'to' => 'q.x']]], [
            '/steps/0/rename migration.no_difference' => 'The field keeps its name.',
            '/steps/2/rename migration.no_difference' => 'The field keeps its name.',
        ]];
        yield 'into a list and out of one' => [['a' => $a, 'r' => self::rows(['x' => $a, 'y' => $a]), 's' => self::rows(['z' => $a])], ['y' => $a, 'r' => self::rows(['x' => $a, 'a' => $a]), 's' => self::rows(['z' => $a])], [['move' => ['from' => 'a', 'to' => 'r.a']], ['rename' => ['from' => 'r.y', 'to' => 'y']]], [
            '/steps/0/move migration.not_possible' => $notList,
            '/steps/1/rename migration.not_possible' => $notList,
        ]];
        yield 'from one list to another' => [['r' => self::rows(['x' => $a, 'y' => $a]), 's' => self::rows(['z' => $a])], ['r' => self::rows(['x' => $a]), 's' => self::rows(['z' => $a, 'y' => $a])], [['move' => ['from' => 'r.y', 'to' => 's.y']]], ['/steps/0/move migration.not_possible' => $notList]];
        yield 'what cannot be computed' => [['a' => $a], ['a' => $a, 'f' => $file, 'p' => self::place(['x' => $a]), 'r' => self::rows(['x' => $a]), 'l' => ['kind' => 'list', 'of' => $a]], [['set' => ['field' => 'f', 'value' => 'old.a']], ['set' => ['field' => 'p', 'value' => 'old.a']], ['set' => ['field' => 'r.x', 'value' => 'old.a']], ['set' => ['field' => 'l', 'value' => 'old.a']]], [
            '/steps/0/set/field migration.not_possible' => 'A file cannot be computed.',
            '/steps/1/set/field migration.not_possible' => 'Only a field with one value can be computed. Name a field of the structure.',
            '/steps/2/set/field migration.not_possible' => 'The list is new, so there are no entries to compute it for.',
            '/steps/3/set/field migration.not_possible' => 'Only a field with one value can be computed. Name a field of the structure.',
        ]];
        yield 'a formula with everything that is wrong' => [['a' => $a], ['a' => $a, 'b' => $a], [['set' => ['field' => 'b', 'value' => 'old.x ~ old.y']]], [
            '/steps/0/set/value migration.unknown_field' => "The former definition has no field \"x\".\nThe former definition has no field \"y\".",
        ]];
        yield 'differences without their steps' => [
            ['a' => $a, 'b' => $a, 'c' => $a, 'd' => $a],
            ['a' => $a + self::REQUIRED, 'b' => $integer, 'd' => $a + ['max_length' => 9], 'e' => $a + self::REQUIRED],
            [],
            [
                '/definition/fields/0/required migration.step_missing' => 'What is there in "a" may not fit any more. Say with "cast" what happens then, or compute it with "set".',
                '/definition/fields/1/kind migration.step_missing' => 'The values of "b" become ones of another kind. Say with "cast" what happens to those that cannot.',
                '/definition/fields/2/max_length migration.step_missing' => 'What is there in "d" may not fit any more. Say with "cast" what happens then, or compute it with "set".',
                '/definition/fields/3/required migration.step_missing' => 'The field "e" is new and always has a value. Say with "set" which.',
                '/definition/fields migration.step_missing' => 'The field "c" is not there any more. Say with "remove" that its values go, or where they go with "rename" or "move".',
            ],
        ];
        yield 'steps without a difference' => [['a' => $a, 'b' => $a, 'c' => $a], ['a' => $a, 'b' => $a, 'd' => $a], [['remove' => ['field' => 'a']], ['cast' => ['field' => 'b']], ['set' => ['field' => 'b', 'value' => '"x"']], ['remove' => ['field' => 'c']], ['cast' => ['field' => 'd']]], [
            '/steps/1/cast/field migration.contradiction' => 'Another step computes "b", so there is nothing to cast.',
        ]];
        yield 'steps without a difference, one for each' => [['a' => $a, 'b' => $a, 'c' => $a, 'p' => self::place(['x' => $a])], ['a' => $a, 'b' => $a, 'd' => $a, 'p' => self::place(['x' => $a])], [['remove' => ['field' => 'a']], ['set' => ['field' => 'b', 'value' => '"x"']], ['remove' => ['field' => 'c']], ['cast' => ['field' => 'd']], ['cast' => ['field' => 'a']], ['set' => ['field' => 'p.x', 'value' => '"x"']]], [
            '/steps/0/remove/field migration.no_difference' => 'The new definition has the field "a" too.',
            '/steps/3/cast/field migration.no_difference' => 'The values of "d" fit as they are, or there are none.',
            '/steps/4/cast/field migration.no_difference' => 'The values of "a" fit as they are, or there are none.',
            '/steps/1/set/field migration.no_difference' => 'The field "b" is as it was. A field that stays is copied.',
            '/steps/5/set/field migration.no_difference' => 'The field "p.x" is as it was. A field that stays is copied.',
        ]];
        yield 'a field that goes with its structure' => [['a' => $a, 'p' => self::place(['x' => $a, 'y' => $a])], ['a' => $a], [['remove' => ['field' => 'p']], ['remove' => ['field' => 'p.x']]], [
            '/steps/1/remove/field migration.no_difference' => 'The field "p.x" goes with "p".',
        ]];
        yield 'a field that stays in its structure' => [['p' => self::place(['x' => $a, 'y' => $a])], ['p' => self::place(['x' => $a])], [['remove' => ['field' => 'p.y']], ['remove' => ['field' => 'p.x']]], [
            '/steps/1/remove/field migration.no_difference' => 'The new definition has the field "p.x" too.',
        ]];
        yield 'a structure that is required, and a value beside it' => [['p' => self::place(['x' => $a])], ['p' => self::place(['x' => $a], self::REQUIRED), 'pq' => $a], [['set' => ['field' => 'pq', 'value' => '"x"']]], [
            '/definition/fields/0/required migration.step_missing' => 'What is there in "p" may not fit any more. Say with "cast" what happens then, or compute it with "set".',
        ]];
        yield 'a value in a list that is required' => [['r' => self::rows(['x' => $a])], ['r' => self::rows(['x' => $a]) + self::REQUIRED], [['cast' => ['field' => 'r']], ['set' => ['field' => 'r.x', 'value' => '"x"']]], [
            '/steps/1/set/field migration.no_difference' => 'The field "r.x" is as it was. A field that stays is copied.',
        ]];
        yield 'steps for what is possible in place' => [['a' => $a + ['max_length' => 5], 'b' => $a + self::REQUIRED, 'c' => $a], ['a' => $a + ['max_length' => 6], 'b' => $a], [['cast' => ['field' => 'a']], ['set' => ['field' => 'b', 'value' => '"x"']], ['remove' => ['field' => 'c']]], [
            '/steps/0/cast/field migration.no_difference' => 'The values of "a" fit as they are, or there are none.',
            '/steps/1/set/field migration.no_difference' => 'The field "b" is as it was. A field that stays is copied.',
        ]];
        yield 'a kind that no value can become' => [['a' => ['kind' => 'boolean'], 'b' => self::place(['x' => $a]), 'c' => $a], ['a' => $integer, 'b' => self::rows(['x' => $a]), 'c' => self::place(['x' => $a])], [['cast' => ['field' => 'a']]], [
            '/definition/fields/0/kind migration.not_possible' => $never('a'),
            '/definition/fields/1/kind migration.not_possible' => $never('b'),
            '/definition/fields/2/kind migration.not_possible' => $never('c'),
        ]];
        yield 'another kind that is computed' => [['a' => $a], ['a' => $integer], [['set' => ['field' => 'a', 'value' => 'length(old.a)']]], [
            '/definition/fields/0/kind migration.step_missing' => 'The values of "a" become ones of another kind. Say with "cast" what happens to those that cannot.',
            '/steps/0/set/field migration.not_possible' => 'The kind of "a" changes with "cast" only. A computed value needs a field with another name.',
        ]];
        yield 'another target' => [['a' => $unit], ['a' => ['to' => 'team'] + $unit], [['cast' => ['field' => 'a']]], [
            '/definition/fields/0/to migration.not_possible' => 'A field points at objects of one type for good. Add a field for the other type.',
        ]];
        yield 'new fields that no step can give a value' => [['a' => $a], ['a' => $a, 'l' => ['kind' => 'list', 'of' => $a] + self::REQUIRED, 'f' => $file + self::REQUIRED, 'p' => self::place(['x' => $a], self::REQUIRED)], [], [
            '/definition/fields/1/required migration.not_possible' => 'No step gives a value to the new field "l". Make it one that is not required.',
            '/definition/fields/2/required migration.not_possible' => 'No step gives a value to the new field "f". Make it one that is not required.',
            '/definition/fields/3/required migration.step_missing' => 'The field "p" is new and always has a value. Say with "set" which.',
        ]];
        yield 'half of a new structure' => [['a' => $a], ['q' => self::place(['z' => $a + self::REQUIRED]), 'p' => self::place(['w' => $a, 'x' => $a, 'y' => $a + self::REQUIRED])], [['move' => ['from' => 'a', 'to' => 'p.x']]], [
            '/definition/fields/1/fields/2/required migration.step_missing' => 'The field "p.y" always has a value, and no step gives it one.',
        ]];
        yield 'null for rows that have a file' => [['r' => ['kind' => 'list', 'max_items' => 3, 'of' => self::place(['x' => $a, 'f' => $file])]], ['r' => ['kind' => 'list', 'max_items' => 2, 'of' => self::place(['x' => $a, 'f' => $file])]], [['cast' => ['field' => 'r', 'on_error' => 'null']]], [
            '/steps/0/cast/on_error migration.null_not_allowed' => 'A file is not dropped on the way. It can only be "reject".',
        ]];
        yield 'a simple field onto a structure' => [['c' => self::place(['x' => $a, 'y' => $a])], ['c' => self::place(['x' => $a]), 'd' => self::place(['x' => $a])], [['move' => ['from' => 'c.y', 'to' => 'd']]], ['/definition/fields/1/kind migration.not_possible' => $never('d')]];
        yield 'a simple field onto a list of structures' => [['c' => self::place(['x' => $a, 'y' => $a])], ['c' => self::place(['x' => $a]), 'd' => self::rows(['x' => $a])], [['move' => ['from' => 'c.y', 'to' => 'd']]], ['/definition/fields/1/kind migration.not_possible' => $never('d')]];
        yield 'null where a value is always needed' => [['a' => $a, 'f' => $file, 'g' => ['kind' => 'list', 'max_items' => 3, 'of' => $file]], ['a' => $integer + self::REQUIRED, 'f' => $file + ['max_size' => 5], 'g' => ['kind' => 'list', 'max_items' => 2, 'of' => $file]], [['cast' => ['field' => 'a', 'on_error' => 'null']], ['cast' => ['field' => 'f', 'on_error' => 'null']], ['cast' => ['field' => 'g', 'on_error' => 'null']]], [
            '/steps/0/cast/on_error migration.null_not_allowed' => 'The field "a" always has a value, so it can only be "reject".',
            '/steps/1/cast/on_error migration.null_not_allowed' => 'A file is not dropped on the way. It can only be "reject".',
            '/steps/2/cast/on_error migration.null_not_allowed' => 'A file is not dropped on the way. It can only be "reject".',
        ]];
    }

    /**
     * @param array<string, mixed> $former
     * @param array<string, mixed> $new
     * @param array<string, string> $expected
     */
    #[DataProvider('ofTheType')]
    public function testWhatIsSaidAboutTheTypeItself(array $former, array $new, array $expected): void
    {
        // GIVEN
        $findings = [];

        // WHEN
        try {
            self::planOf(self::definition(['a' => self::TEXT], $former), self::document(['a' => self::TEXT], $new), []);
        } catch (MigrationNotValid $refusal) {
            $findings = self::findings($refusal->findings);
        }

        // THEN
        self::assertSame($expected, $findings);
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>, array<string, string>}> */
    public static function ofTheType(): iterable
    {
        yield 'versioned from now on' => [[], ['versioned' => true], []];
        yield 'audited from now on' => [[], ['audited' => true], []];
        yield 'erasable from now on' => [[], ['erasable' => true], []];
        yield 'not erasable any more' => [['erasable' => true, 'versioned' => true, 'audited' => true], ['versioned' => true, 'audited' => true], []];
        yield 'neither versioned nor audited any more' => [['versioned' => true, 'audited' => true], ['erasable' => true], [
            '/definition/versioned migration.not_possible' => 'It cannot be switched off, because the revisions of its objects would be lost.',
            '/definition/audited migration.not_possible' => 'It cannot be switched off, because who changed its objects would be lost.',
        ]];
        yield 'another type' => [[], ['name' => 'book'], ['/definition/name definition.other_name' => 'It is the definition of "contract". A type keeps its name.']];
    }

    public function testFilesFollowTheirFields(): void
    {
        // GIVEN
        $file = ['kind' => 'file'];
        $files = ['kind' => 'list', 'of' => $file];
        $former = ['a' => $file, 'b' => $file, 'c' => $files, 'gone' => $file, 'stays' => $file, 'p' => self::place(['x' => $file, 'z' => self::TEXT]), 'title' => self::TEXT];

        // WHEN
        $plan = self::plan($former, ['b' => $file, 'a' => $file, 'd' => $files, 'stays' => $file, 'q' => self::place(['x' => $file, 'z' => self::TEXT]), 'name' => self::TEXT, 'new' => $file], [
            ['rename' => ['from' => 'a', 'to' => 'b']], ['rename' => ['from' => 'b', 'to' => 'a']], ['rename' => ['from' => 'c', 'to' => 'd']], ['remove' => ['field' => 'gone']], ['rename' => ['from' => 'p', 'to' => 'q']], ['rename' => ['from' => 'title', 'to' => 'name']],
        ]);
        $moves = $plan->fileMoves();

        // THEN
        self::assertSame(['a' => 'b', 'b' => 'a', 'c' => 'd', 'gone' => null, 'p.x' => 'q.x'], array_map(static fn(?FieldPath $to): ?string => $to?->value, iterator_to_array($moves)));
        self::assertCount(5, $moves);
        self::assertSame(
            ['a' => 'b', 'b' => 'a', 'c' => 'd', 'gone' => null, 'p' => 'q', 'p.x' => 'q.x', 'p.z' => 'q.z', 'title' => 'name'],
            array_map(static fn(?FieldPath $to): ?string => $to?->value, iterator_to_array($plan->succession())),
        );
    }

    public function testComputedFieldsAreKnown(): void
    {
        // WHEN
        $plan = self::plan(['a' => self::TEXT], ['a' => self::TEXT, 'b' => self::TEXT], [['set' => ['field' => 'b', 'value' => 'old.a']]]);

        // THEN
        self::assertSame([false, true], [$plan->computes(new FieldPath('a')), $plan->computes(new FieldPath('b'))]);
    }
}
