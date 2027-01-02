<?php

declare(strict_types=1);

namespace App\Tests\Application\Definitions;

use App\Application\Definitions\DefinitionJson;
use App\Application\Definitions\DefinitionPath;
use App\Application\Definitions\DefinitionPaths;
use App\Application\Definitions\DirectoryPath;
use App\Application\Definitions\Exception\DirectoryNotUsable;
use App\Application\Definitions\Exception\StoreRefused;
use App\Application\Definitions\ExportDefinitions;
use App\Application\Definitions\ExportMigrations;
use App\Application\Definitions\ExportReport;
use App\Application\Definitions\ReadFile;
use App\Application\Definitions\StoreAddress;
use App\Application\Definitions\StoredProfile;
use App\Application\Definitions\StoredType;
use App\Application\Types\TypeNames;
use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\ProfileName;
use App\Domain\Migrations\Document\MigrationDocuments;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeVersion;
use App\Tests\Application\Definitions\Fake\InMemoryDirectory;
use App\Tests\Application\Definitions\Fake\OneStore;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ExportDefinitionsTest extends TestCase
{
    private const string BARE = '{"name":"unit","description":"A unit.","fields":[{"kind":"text","name":"name","classification":"public","description":"Its name.","filterable":true,"max_length":20},{"kind":"integer","name":"size","classification":"public","description":"Its size.","filterable":true}]}';

    private const string LOOKUP = '"lookups":[{"equal":["name"],"sort":"size"}]';

    private const string OTHER_LOOKUP = '"lookups":[{"equal":["size"],"sort":"name"}]';

    private const string PROFILE = '{"description":"Reads.","types":{"unit":{"classifications":{"internal":"show","public":"show"},"fields":{"name":"mask","size":"show"}},"note":{}}}';

    public function testAnEmptyDirectoryGetsEverythingButTheLookups(): void
    {
        // GIVEN
        $directory = new InMemoryDirectory();

        // WHEN
        $report = self::export($directory, self::with(self::BARE, self::LOOKUP));

        // THEN
        self::assertSame(['types/unit.json' => self::BARE, 'profiles/staff.json' => self::PROFILE], $directory->files);
        self::assertSame([['types/unit.json', 'profiles/staff.json'], 0, [], ['unit'], [], []], self::said($report));
    }

    /** @param array<int, list<string>|int> $said */
    #[TestWith([self::BARE, self::BARE, false, null, [1 => 2, 3 => []]])]
    #[TestWith([self::LOOKUP, self::BARE, false, null, [1 => 2, 3 => ['unit']]])]
    #[TestWith([self::LOOKUP, self::LOOKUP, false, null, [1 => 2, 3 => []]])]
    #[TestWith([self::LOOKUP, self::OTHER_LOOKUP, false, null, [1 => 2, 4 => ['unit']]])]
    #[TestWith([self::LOOKUP, '"lookups":[]', false, null, [1 => 2, 3 => [], 4 => ['unit']]])]
    #[TestWith([self::BARE, self::LOOKUP, false, null, [1 => 2, 4 => ['unit']]])]
    #[TestWith([self::LOOKUP, self::BARE, true, self::LOOKUP, [1 => 1, 3 => []]])]
    #[TestWith([self::LOOKUP, self::OTHER_LOOKUP, true, self::LOOKUP, [1 => 1, 4 => []]])]
    #[TestWith([self::BARE, self::LOOKUP, true, self::BARE, [1 => 1, 4 => []]])]
    public function testTheLookupsOfAFileStayUnlessThoseOfTheStoreAreAskedFor(string $ofStore, string $ofFile, bool $withLookups, ?string $written, array $said): void
    {
        // GIVEN
        $text = static fn(string $one): string => $one === self::BARE ? self::BARE : self::with(self::BARE, $one);
        $directory = new InMemoryDirectory($before = ['profiles/staff.json' => self::PROFILE, 'types/unit.json' => $text($ofFile)]);

        // WHEN
        $report = self::said(self::export($directory, $text($ofStore), withLookups: $withLookups));

        // THEN
        self::assertSame($written === null ? $before : array_replace($before, ['types/unit.json' => $text($written)]), $directory->files);
        self::assertSame($said, array_intersect_key($report, $said));
    }

    /** @param list<string> $own */
    #[TestWith([self::LOOKUP, self::LOOKUP, ['unit']])]
    #[TestWith(['"lookups":[]', '"lookups":[]', []])]
    #[TestWith([null, null, []])]
    public function testAChangedTypeKeepsTheLookupsOfItsFile(?string $before, ?string $after, array $own): void
    {
        // GIVEN
        $old = str_replace('A unit.', 'It was this.', self::BARE);
        $directory = new InMemoryDirectory(['types/unit.json' => $before === null ? $old : self::with($old, $before)]);

        // WHEN
        $report = self::export($directory, self::BARE);

        // THEN
        self::assertSame($after === null ? self::BARE : self::with(self::BARE, $after), $directory->files['types/unit.json']);
        self::assertSame($own, self::said($report)[4]);
    }

    public function testLookupsOfFieldsThatAreGoneAreLost(): void
    {
        // GIVEN
        $directory = new InMemoryDirectory(['types/unit.json' => self::with(self::BARE, self::LOOKUP)]);
        $now = '{"name":"unit","description":"A unit.","fields":[{"kind":"text","name":"name","classification":"public","description":"Its name."}]}';

        // WHEN
        $report = self::export($directory, $now);

        // THEN
        self::assertSame($now, $directory->files['types/unit.json']);
        self::assertSame([[], [], ['unit']], \array_slice(self::said($report), 3));
    }

    #[TestWith(['{"types": {"note": {}, "unit": {"fields": {"size": "show", "name": "mask"}, "classifications": {"public": "show", "internal": "show"}}}, "parameters": [], "description": "Reads."}', true])]
    #[TestWith(['{"types": {"note": {}, "unit": {"fields": {"size": "show", "name": "show"}, "classifications": {"public": "show", "internal": "show"}}}, "description": "Reads."}', false])]
    #[TestWith(['{"types": {"unit": {"fields": {"size": "show", "name": "mask"}, "classifications": {"public": "show", "internal": "show"}}}, "description": "Reads."}', false])]
    public function testAProfileThatMeansTheSameStaysAsItIs(string $file, bool $stays): void
    {
        // GIVEN
        $directory = new InMemoryDirectory(['types/unit.json' => str_replace(',', ",\n", self::BARE), 'profiles/staff.json' => $file]);

        // WHEN
        $report = self::export($directory, self::BARE);

        // THEN
        self::assertSame($stays ? $file : self::PROFILE, $directory->files['profiles/staff.json']);
        self::assertSame([$stays ? [] : ['profiles/staff.json'], $stays ? 2 : 1], \array_slice(self::said($report), 0, 2));
    }

    public function testNothingIsRemovedBecauseTheStoreDoesNotHaveIt(): void
    {
        // GIVEN
        $directory = new InMemoryDirectory(['types/payroll.json' => 'not even JSON', 'profiles/unit.json' => '{}']);

        // WHEN
        $report = self::export($directory, self::BARE);

        // THEN
        self::assertSame('not even JSON', $directory->files['types/payroll.json']);
        self::assertSame(['types/payroll.json', 'profiles/unit.json'], self::said($report)[2]);
    }

    /** What is in the file could be the work of somebody. */
    #[TestWith(['types/unit.json', '{"name": "unit"', 'types/unit.json: '])]
    #[TestWith(['types/unit.json', '{"name": "unit", "description": "A.", "fields": []}', 'types/unit.json: /fields '])]
    #[TestWith(['profiles/staff.json', '{"description": "A.", "types": {}}', 'profiles/staff.json: /types '])]
    public function testAFileThatCannotBeReadStopsItBeforeAnythingIsWritten(string $path, string $text, string $message): void
    {
        // GIVEN
        $directory = new InMemoryDirectory([$path => $text]);

        // WHEN
        try {
            self::export($directory, self::BARE);
            self::fail('It was written over.');
        } catch (DirectoryNotUsable $refusal) {
            // THEN
            self::assertSame(0, strpos($refusal->getMessage(), $message), $refusal->getMessage());
            self::assertSame([$path => $text], $directory->files);
        }
    }

    #[TestWith(['{"name":"unit","description":"A.","fields":[],"later":1}', self::PROFILE, 'unit'])]
    #[TestWith([self::BARE, '{"description":"A.","types":{"unit":{"later":1}}}', 'staff'])]
    public function testAStoreThatIsNewerThanTheCommandIsNamed(string $type, string $profile, string $name): void
    {
        // GIVEN
        $directory = new InMemoryDirectory($before = ['profiles/staff.json' => self::PROFILE]);

        // WHEN
        try {
            self::export($directory, $type, $profile);
            self::fail('It was written.');
        } catch (StoreRefused $refusal) {
            // THEN
            self::assertStringContainsString(\sprintf('something in "%s" this version', $name), $refusal->getMessage());
            self::assertSame($before, $directory->files);
        }
    }

    private static function export(InMemoryDirectory $directory, string $type, string $profile = self::PROFILE, bool $withLookups = false): ExportReport
    {
        $store = new OneStore(new StoredType(new TypeName('unit'), TypeVersion::first(), new DefinitionJson($type)), new StoredProfile(new ProfileName('staff'), new RevisionNumber(1), new DefinitionJson($profile)));

        return new ExportDefinitions($store, $directory, $parser = new TypeDefinitionParser(), $profiles = new AccessDocuments(), new ExportMigrations(new ReadFile($parser, $profiles, $migrations = new MigrationDocuments($parser)), $parser, $migrations))(new StoreAddress('http://store'), new DirectoryPath('/definitions'), $withLookups);
    }

    private static function with(string $definition, string $member): string
    {
        return substr($definition, 0, -1) . ',' . $member . '}';
    }

    /** @return array{list<string>, int, list<string>, list<string>, list<string>, list<string>} */
    private static function said(ExportReport $report): array
    {
        $paths = static fn(DefinitionPaths $paths): array => array_map(static fn(DefinitionPath $path): string => $path->value, iterator_to_array($paths, false));
        $names = static fn(TypeNames $names): array => array_map(static fn(TypeName $name): string => $name->value, iterator_to_array($names, false));

        return [$paths($report->written), $report->same, $paths($report->unknown), $names($report->withoutLookups), $names($report->ownLookups), $names($report->lostLookups)];
    }
}
