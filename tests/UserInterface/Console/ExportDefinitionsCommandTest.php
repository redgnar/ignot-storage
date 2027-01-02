<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Console;

use App\Application\Definitions\DefinitionJson;
use App\Application\Definitions\ExportDefinitions;
use App\Application\Definitions\ExportMigrations;
use App\Application\Definitions\Port\RemoteStores;
use App\Application\Definitions\ReadFile;
use App\Application\Definitions\StoredMigrations;
use App\Application\Definitions\StoredType;
use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Migrations\Document\MigrationDocuments;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeVersion;
use App\Infrastructure\Definitions\HttpRemoteStores;
use App\Tests\Application\Definitions\Fake\InMemoryDirectory;
use App\Tests\Application\Definitions\Fake\OneStore;
use App\UserInterface\Console\ExportDefinitionsCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

final class ExportDefinitionsCommandTest extends TestCase
{
    private const string TYPE = '{"name": "%s", "description": "A.", "fields": [{"name": "size", "kind": "integer", "classification": "public", "description": "A.", "filterable": %s}, {"name": "rank", "kind": "integer", "classification": "public", "description": "A.", "filterable": true}]%s}';

    private const string LOOKUP = ', "lookups": [{"equal": ["size"], "sort": "rank"}]';

    public function testItNamesWhatItDidNotWrite(): void
    {
        // GIVEN
        $store = new OneStore(...array_map(static fn(string $name, string $filterable, string $lookups): StoredType => new StoredType(new TypeName($name), TypeVersion::first(), new DefinitionJson(\sprintf(self::TYPE, $name, $filterable, $lookups)), new StoredMigrations(), $name === 'unit'), ['lost', 'note', 'unit'], ['false', 'true', 'true'], ['', self::LOOKUP, '']));
        $files = ['lost' => \sprintf(self::TYPE, 'lost', 'true', self::LOOKUP), 'unit' => \sprintf(self::TYPE, 'unit', 'true', self::LOOKUP), 'old' => ''];
        $directory = new InMemoryDirectory(array_combine(array_map(static fn(string $name): string => "types/$name.json", array_keys($files)), $files));

        // THEN
        self::assertSame([0, <<<'TEXT'
            written: types/lost.json
            written: types/note.json
            Lookups of the store that were left out (--with-lookups writes them): note
            Files that keep lookups of their own, which the store does not have: unit
            Files that lost their lookups, because these do not go with the fields any more: lost
            Types with a migration that is not over, which is in no file: unit
            Files of what the store does not have, or has not done: types/old.json
            Written: 2, as they were: 1

            TEXT], self::export($store, $directory, 'https://store'));
    }

    public function testAMistakeIsToldFromAFailure(): void
    {
        // THEN
        self::assertSame([2, "The address of a store is like \"https://store.internal\".\n"], self::export(new OneStore(), new InMemoryDirectory(), ''));

        [$status, $said] = self::export(new HttpRemoteStores(''), new InMemoryDirectory(), 'http://127.0.0.1:1');
        self::assertSame(1, $status);
        self::assertStringStartsWith('The store at http://127.0.0.1:1 does not answer: ', $said);
    }

    /** @return array{int, string} */
    private static function export(RemoteStores $stores, InMemoryDirectory $directory, string $store): array
    {
        $output = new BufferedOutput();
        $command = new ExportDefinitionsCommand(new ExportDefinitions($stores, $directory, $parser = new TypeDefinitionParser(), $profiles = new AccessDocuments(), new ExportMigrations(new ReadFile($parser, $profiles, $migrations = new MigrationDocuments($parser)), $parser, $migrations)));

        return [$command(new SymfonyStyle(new ArrayInput([]), $output), '/definitions', $store), $output->fetch()];
    }
}
