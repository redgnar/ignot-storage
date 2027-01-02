<?php

declare(strict_types=1);

namespace App\Tests\Application\Access;

use App\Application\Access\AffectedProfile;
use App\Application\Access\FindAffectedProfiles;
use App\Application\Access\SavedProfile;
use App\Domain\Access\WidenedField;
use App\Domain\Types\Change\FieldBeginnings;
use App\Domain\Types\Change\FieldSuccession;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeDefinitionParser;
use Ingot\Error\MappingError;

final class FindAffectedProfilesTest extends AccessTestCase
{
    public function testTheProfilesThatCloseOrBeginToShowSomethingAreNamed(): void
    {
        // GIVEN
        $public = '"classifications": {"public": "show"}';
        $this->save('all', \sprintf('{"description": "A.", "types": {"contract": {%s}}}', $public));
        $this->save('closing', \sprintf('{"description": "A.", "types": {"contract": {%s, "filter": "number > 3", "fields": {"note": "hide"}}, "unit": {}}}', $public));
        $this->save('filtered', \sprintf('{"description": "A.", "parameters": ["n"], "types": {"contract": {%s, "filter": "number == given.n"}}}', $public));
        $this->save('nothing_left', '{"description": "A.", "types": {"contract": {"fields": {"scan": "show"}}}}');
        $this->save('nothing_before', '{"description": "A.", "types": {"contract": {}}}');
        $this->save('others', \sprintf('{"description": "A.", "types": {"unit": {%s}}}', $public));
        $this->save('same', '{"description": "A.", "types": {"contract": {"fields": {"unit": "show"}}}}');
        $this->save('closed_already', '{"description": "A.", "types": {"contract": {"classifications": {"public": "show"}, "filter": "place.city == \'x\'"}}}');
        $former = self::definition(['unit' => 'public', 'number' => 'public', 'note' => 'public', 'scan' => 'secret', 'inner' => 'secret']);

        // WHEN
        $found = new FindAffectedProfiles($this->profiles)(
            $former,
            self::definition(['unit' => 'public', 'number' => 'public', 'text' => 'secret', 'scan' => 'secret', 'inner' => 'public', 'added' => 'public']),
            new FieldSuccession(['note' => new FieldPath('text')]),
            new FieldBeginnings(),
            new FieldBeginnings(),
        );

        // THEN
        $shown = ['inner hide show', 'added hide show'];
        self::assertSame([
            'all' => [[], $shown],
            'closing' => [['/types/contract/fields/note profile.unknown_field The type has no field "note".'], []],
            'filtered' => [[], $shown],
        ], self::described($found));

        // WHEN
        $found = new FindAffectedProfiles($this->profiles)($former, self::definition(['unit' => 'public', 'scan' => 'secret']), new FieldSuccession(), new FieldBeginnings(), new FieldBeginnings());

        // THEN
        self::assertSame(['closing', 'filtered'], array_keys(self::described($found)));
        self::assertCount(2, $found);
    }

    public function testAProfileThatCanWriteLessOrMoreIsNamed(): void
    {
        // GIVEN
        $save = fn(string $name, string $rule): SavedProfile => $this->save($name, \sprintf('{"description": "A.", "types": {"contract": %s}}', $rule));
        $save('changes', '{"classifications": {"public": "write"}, "may": {"change": {}}}');
        $save('creates', '{"classifications": {"public": "write"}, "fields": {"unit": "write"}, "may": {"create": {}, "change": {"filter": "number == 1"}}}');
        $save('cannot_already', '{"classifications": {"public": "show"}, "may": {"create": {"filter": "place.city == \'x\'"}}}');

        // WHEN
        $found = new FindAffectedProfiles($this->profiles)(
            self::definition(['unit' => 'public', 'number' => 'public']),
            self::definition(['unit' => 'public', 'note' => 'public', 'must' => 'secret'], ['must']),
            new FieldSuccession(),
            new FieldBeginnings(),
            new FieldBeginnings(),
        );

        // THEN
        $described = [];

        foreach ($found as $profile) {
            $described[$profile->name->value] = array_map(static fn(MappingError $error): string => $error->pointer->toString() . ' ' . $error->code, $profile->unwritable->errors);
        }

        self::assertSame([
            'cannot_already' => [],
            'changes' => [],
            'creates' => ['/types/contract/may/create profile.required_not_writable', '/types/contract/may/change/filter query.unknown_field'],
        ], $described);
        self::assertSame([[], ['note hide write']], self::described($found)['changes']);
    }

    public function testAProfileThatShowsNothingAnyMoreIsNamed(): void
    {
        // GIVEN
        $this->save('nothing_left', '{"description": "A.", "types": {"contract": {"classifications": {"public": "show"}}}}');
        $this->save('nothing_before', '{"description": "A.", "types": {"contract": {}}}');

        // WHEN
        $found = new FindAffectedProfiles($this->profiles)(self::definition(['unit' => 'public']), self::definition(['unit' => 'secret']), new FieldSuccession(), new FieldBeginnings(), new FieldBeginnings());

        // THEN
        self::assertSame(['nothing_left' => [['/types/contract profile.shows_nothing The profile shows no field of the type any more.'], []]], self::described($found));
    }

    public function testAProfileThatNamesAnotherFieldThanItWasSavedForIsNamed(): void
    {
        // GIVEN
        $this->save('ruled', '{"description": "A.", "types": {"contract": {"fields": {"note": "show", "number": "show"}}}}');
        $this->save('filtered', '{"description": "A.", "types": {"contract": {"classifications": {"public": "show"}, "filter": "number == 1"}}}');
        $definition = self::definition(['number' => 'public', 'note' => 'public']);

        // WHEN
        $found = new FindAffectedProfiles($this->profiles)($definition, $definition, new FieldSuccession(), new FieldBeginnings(), new FieldBeginnings(['note' => new MajorVersion(2), 'number' => new MajorVersion(1)]));

        // THEN
        $message = 'A migration has put another field under a name that is used here. Save the profile again when it is right for that one.';
        self::assertSame(['ruled' => [['/types/contract/fields/note profile.other_field ' . $message], []]], self::described($found));

        // WHEN
        $found = new FindAffectedProfiles($this->profiles)($definition, $definition, new FieldSuccession(), new FieldBeginnings(), new FieldBeginnings(['number' => new MajorVersion(2)]));

        // THEN
        self::assertSame(['filtered' => [['/types/contract/filter profile.other_field ' . $message], []], 'ruled' => [['/types/contract/fields/number profile.other_field ' . $message], []]], self::described($found));
    }

    /**
     * @param iterable<AffectedProfile> $profiles
     *
     * @return array<string, array{list<string>, list<string>}>
     */
    private static function described(iterable $profiles): array
    {
        $described = [];

        foreach ($profiles as $one) {
            $described[$one->name->value] = [
                array_map(static fn(MappingError $error): string => \sprintf('%s %s %s', $error->pointer->toString(), $error->code, $error->message), $one->findings->errors),
                array_map(static fn(WidenedField $field): string => \sprintf('%s %s %s', $field->field->value, $field->before->visibility->value, $field->now->visibility->value), iterator_to_array($one->shown, false)),
            ];
        }

        return $described;
    }

    /**
     * @param array<string, string> $fields the classification of each, all of them numbers that can be filtered by
     * @param list<string> $required
     */
    private static function definition(array $fields, array $required = []): TypeDefinition
    {
        $described = array_map(static fn(string $name, string $classification): array => ['name' => $name, 'kind' => 'integer', 'filterable' => true, 'classification' => $classification, 'description' => 'A field.', 'required' => \in_array($name, $required, true)], array_keys($fields), $fields);

        return new TypeDefinitionParser()->parse(json_encode(['name' => 'contract', 'description' => 'A contract.', 'fields' => $described], \JSON_THROW_ON_ERROR));
    }
}
