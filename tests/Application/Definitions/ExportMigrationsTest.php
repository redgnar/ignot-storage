<?php

declare(strict_types=1);

namespace App\Tests\Application\Definitions;

use App\Application\Definitions\DefinitionJson;
use App\Application\Definitions\DirectoryPath;
use App\Application\Definitions\Exception\DirectoryNotUsable;
use App\Application\Definitions\Exception\StoreRefused;
use App\Application\Definitions\ExportDefinitions;
use App\Application\Definitions\ExportMigrations;
use App\Application\Definitions\ExportReport;
use App\Application\Definitions\ReadFile;
use App\Application\Definitions\StoreAddress;
use App\Application\Definitions\StoredMigration;
use App\Application\Definitions\StoredMigrations;
use App\Application\Definitions\StoredType;
use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Migrations\Document\MigrationDocuments;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeVersion;
use App\Tests\Application\Definitions\Fake\InMemoryDirectory;
use App\Tests\Application\Definitions\Fake\OneStore;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** Each letter is the type with that one field. "a>b" is a migration that renames it, "a!b" one that removes it and has a new one. */
final class ExportMigrationsTest extends TestCase
{
    private const string LOOKUPS = '"lookups":[{"equal":["%s"],"sort":"rank"}]';

    /**
     * @param list<string> $done
     * @param array<string, string> $files
     * @param array<string, string> $written
     * @param list<string> $unknown
     */
    #[TestWith([[], [], []])]
    #[TestWith([['a>b'], [], ['01-in-place' => 'a', '02-migration' => 'a>b']])]
    #[TestWith([['a>b', 'b>c'], [], ['01-in-place' => 'a', '02-migration' => 'a>b', '03-migration' => 'b>c']])]
    #[TestWith([['a>b', 'c>d'], [], ['01-in-place' => 'a', '02-migration' => 'a>b', '03-in-place' => 'c', '04-migration' => 'c>d']])]
    #[TestWith([['a>b'], ['1' => 'a', '07-first' => 'a>b'], []])]
    #[TestWith([['a>b'], ['07-first' => 'a>b'], []])]
    #[TestWith([['a>b', 'b>c'], ['07-first' => 'a>b'], ['08-migration' => 'b>c']])]
    #[TestWith([['a>b', 'c>d'], ['07-first' => 'a>b'], ['08-in-place' => 'c', '09-migration' => 'c>d']])]
    #[TestWith([['a>b', 'c>d'], ['07-first' => 'a>b', '08-wider' => 'c'], ['09-migration' => 'c>d']])]
    #[TestWith([['a>b'], ['1' => 'a'], ['02-migration' => 'a>b']])]
    #[TestWith([['a>b'], ['1' => 'a', '2' => 'c'], ['03-in-place' => 'a', '04-migration' => 'a>b'], ['migrations/unit/2.json']])]
    #[TestWith([['a>b', 'b>a'], ['2' => 'a>b', '3' => 'b>a'], []])]
    #[TestWith([['a>b', 'b>a'], ['1' => 'a', '2' => 'a>b'], ['03-migration' => 'b>a']])]
    #[TestWith([['a>b', 'b>a', 'a>b'], ['1' => 'a', '2' => 'a>b'], ['03-migration' => 'b>a', '04-migration' => 'a>b']])]
    #[TestWith([['a>b', 'b>c'], ['1' => 'b>c'], []])]
    public function testWhatNoFileSaysGetsTheNextNumbers(array $done, array $files, array $written, array $unknown = []): void
    {
        // GIVEN
        $before = self::files($files);
        $directory = new InMemoryDirectory($before);

        // WHEN
        $report = self::export($directory, $done);

        // THEN
        $expected = [...$before, ...self::files($written)];
        $now = $directory->files;
        unset($now['types/unit.json']);
        ksort($expected);
        ksort($now);
        self::assertSame($expected, $now);
        self::assertSame($unknown, array_column(iterator_to_array($report->unknown), 'value'));

        self::assertCount(0, self::export($directory, $done)->written);
    }

    public function testAFileOfWhatTheStoreHasNotDoneStaysAndIsNamed(): void
    {
        // GIVEN
        $directory = new InMemoryDirectory($before = self::files(['1' => 'a>b', '2' => 'b>c']) + ['migrations/units/1.json' => 'not even JSON']);

        // WHEN
        $report = self::export($directory, ['a>b']);

        // THEN
        unset($directory->files['types/unit.json']);
        self::assertSame($before, $directory->files);
        self::assertSame(['migrations/unit/2.json', 'migrations/units/1.json'], array_column(iterator_to_array($report->unknown), 'value'));
    }

    public function testAFileWithOtherStepsGetsThoseOfTheStoreAndKeepsItsLookups(): void
    {
        // GIVEN
        $withLookups = static fn(string $file): string => str_replace('},"steps"', ',' . \sprintf(self::LOOKUPS, 'b') . '},"steps"', $file);
        $directory = new InMemoryDirectory(['migrations/unit/1.json' => $withLookups(self::file('a!b'))]);

        // WHEN
        $report = self::export($directory, ['a>b']);

        // THEN
        self::assertSame($withLookups(self::file('a>b')), $directory->files['migrations/unit/1.json']);
        self::assertSame(['migrations/unit/1.json', 'types/unit.json'], array_keys($directory->files));
        self::assertSame([2, 0], [\count($report->written), $report->same]);
    }

    public function testLookupsOfTheStoreAreInNoMigration(): void
    {
        // GIVEN
        $directory = new InMemoryDirectory();

        // WHEN
        self::export($directory, ['a>b'], \sprintf(self::LOOKUPS, 'a'), \sprintf(self::LOOKUPS, 'b'));

        // THEN
        unset($directory->files['types/unit.json']);
        self::assertSame(self::files(['01-in-place' => 'a', '02-migration' => 'a>b']), $directory->files);
    }

    public function testATypeWithAMigrationThatIsNotOverIsNamed(): void
    {
        // WHEN
        $report = self::export(new InMemoryDirectory(), [], isMigrating: true);

        // THEN
        self::assertSame(['unit'], array_column(iterator_to_array($report->migrating), 'value'));
    }

    /** @param array<string, string> $files */
    #[TestWith([['migrations/unit/1.json' => '{"definition": {}}'], 'migrations/unit/1.json: /definition/'])]
    #[TestWith([['migrations/unit/first.json' => '{}'], 'migrations/unit/first.json: The name of the file'])]
    #[TestWith([['migrations/unit/1.json' => '{"name":"unit"'], 'migrations/unit/1.json: '])]
    public function testAFileThatCannotBeReadStopsItBeforeAnythingIsWritten(array $files, string $message): void
    {
        // GIVEN
        $directory = new InMemoryDirectory($files);

        // THEN
        $this->expectException(DirectoryNotUsable::class);
        $this->expectExceptionMessage($message);

        // WHEN
        try {
            self::export($directory, ['a>b']);
        } finally {
            self::assertSame($files, $directory->files);
        }
    }

    public function testTwoFilesWithOneNumberStopIt(): void
    {
        // THEN
        $this->expectException(DirectoryNotUsable::class);
        $this->expectExceptionMessage('migrations/unit/1-b.json: migrations/unit/01-a.json has the same number');

        // WHEN
        self::export(new InMemoryDirectory(self::files(['01-a' => 'a', '1-b' => 'a>b'])), ['a>b']);
    }

    public function testAStepThisVersionDoesNotKnowIsOfANewerStore(): void
    {
        // GIVEN
        $type = new StoredType(new TypeName('unit'), TypeVersion::first(), new DefinitionJson(self::file('b')), new StoredMigrations(
            new StoredMigration(TypeVersion::first(), new DefinitionJson(self::file('a')), new DefinitionJson(str_replace('"rename"', '"later"', self::file('a>b')))),
        ));

        // THEN
        $this->expectException(StoreRefused::class);
        $this->expectExceptionMessage('something in "unit" this version');

        // WHEN
        self::exportType(new InMemoryDirectory(), $type);
    }

    /** @param list<string> $done */
    private static function export(InMemoryDirectory $directory, array $done, string $from = '', string $to = '', bool $isMigrating = false): ExportReport
    {
        $with = static fn(string $definition, string $lookups): string => $lookups === '' ? $definition : substr($definition, 0, -1) . ',' . $lookups . '}';
        $migrations = array_map(static fn(string $one): StoredMigration => new StoredMigration(
            TypeVersion::first(),
            new DefinitionJson($with(self::file($one[0]), $from)),
            new DefinitionJson(str_replace(self::file($one[2]), $with(self::file($one[2]), $to), self::file($one))),
        ), $done);
        $now = $done === [] ? 'a' : array_last($done)[2];

        return self::exportType($directory, new StoredType(new TypeName('unit'), TypeVersion::first(), new DefinitionJson(self::file($now)), new StoredMigrations(...$migrations), $isMigrating));
    }

    private static function exportType(InMemoryDirectory $directory, StoredType $type): ExportReport
    {
        $parser = new TypeDefinitionParser();
        $migrations = new MigrationDocuments($parser);
        $profiles = new AccessDocuments();

        return new ExportDefinitions(new OneStore($type), $directory, $parser, $profiles, new ExportMigrations(new ReadFile($parser, $profiles, $migrations), $parser, $migrations))(new StoreAddress('http://store'), new DirectoryPath('/definitions'), false);
    }

    /**
     * @param array<array-key, string> $files
     *
     * @return array<string, string>
     */
    private static function files(array $files): array
    {
        $texts = [];

        foreach ($files as $name => $what) {
            $texts['migrations/unit/' . $name . '.json'] = self::file($what);
        }

        return $texts;
    }

    private static function file(string $what): string
    {
        $field = '{"kind":"integer","name":"%s","classification":"public","description":"A field.","filterable":true}';
        $definition = \sprintf('{"name":"unit","description":"A unit.","fields":[%s,%s]}', \sprintf($field, substr($what, -1)), \sprintf($field, 'rank'));

        return match ($what[1] ?? '') {
            '>' => \sprintf('{"definition":%s,"steps":[{"rename":{"from":"%s","to":"%s"}}]}', $definition, $what[0], $what[2]),
            '!' => \sprintf('{"definition":%s,"steps":[{"remove":{"field":"%s"}}]}', $definition, $what[0]),
            default => $definition,
        };
    }
}
