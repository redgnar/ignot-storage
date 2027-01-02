<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Application\Definitions\Exception\DirectoryNotUsable;
use App\Application\Definitions\Exception\StoreRefused;
use App\Application\Definitions\Port\DefinitionDirectory;
use App\Domain\Migrations\Document\MigrationDocuments;
use App\Domain\Migrations\Exception\MigrationNotValid;
use App\Domain\Migrations\MigrationRequest;
use App\Domain\Types\Exception\DefinitionNotValid;
use App\Domain\Types\Lookups;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;

/** Finds what a type went through in the store and no file says. */
final readonly class ExportMigrations
{
    public function __construct(private ReadFile $readFile, private TypeDefinitionParser $parser, private MigrationDocuments $documents) {}

    /**
     * @throws DirectoryNotUsable when a file of the type cannot be read
     * @throws StoreRefused
     */
    public function __invoke(StoredType $type, DefinitionDirectory $directory, DefinitionPaths $there): ExportedMigrations
    {
        [$files, $read, $texts] = $this->files($type->name, $directory, $there);
        [$elements, $jsons] = $this->elements($type);
        $known = self::known($elements, $read);
        $changed = [];

        foreach ($known as $index => $number) {
            if ($elements[$index]->steps !== null && $elements[$index]->steps !== $read[$number]->steps) {
                $changed[] = new SentFile($files[$number], $texts[$number]->withStepsOf($jsons[$index]));
            }
        }

        $next = (array_key_last($read) ?? 0) + 1;
        $at = array_last($read)?->definition;

        $done = (array_key_last($known) ?? -1) + 1;

        // A file that is missing before one that is known was taken away on purpose. Of a migration that is new, what it starts from is looked at too.
        foreach (\array_slice($elements, $done - $done % 2, preserve_keys: true) as $index => $element) {
            if ($element->steps !== null || $element->definition !== $at) {
                $name = \sprintf('%02d-%s', $next++, $element->steps === null ? 'in-place' : 'migration');
                $changed[] = new SentFile(DefinitionPath::migration($type->name->value, $name), $jsons[$index]);
            }

            $at = $element->definition;
        }

        return new ExportedMigrations(new SentFiles(...$changed), new DefinitionPaths(...array_map(static fn(int $number): DefinitionPath => $files[$number], array_values($known))));
    }

    /**
     * @param list<MigrationElement> $elements
     * @param array<int, MigrationElement> $files by their numbers
     *
     * @return array<int, int> the number of the file for the index of the element
     */
    private static function known(array $elements, array $files): array
    {
        // What a migration led to is there a second time, as what the next one starts from.
        $own = array_filter($elements, static fn(MigrationElement $one, int $index): bool => $one->steps !== null || $one->definition !== ($elements[$index - 1]->definition ?? null), \ARRAY_FILTER_USE_BOTH);
        $indexes = array_keys($own);
        $known = [];

        foreach (MigrationElement::inBoth(array_values($own), $files, static fn(MigrationElement $one, MigrationElement $file): bool => $one->definition === $file->definition && ($one->steps === null || $file->steps !== null)) as $index => $number) {
            $known[$indexes[$index]] = $number;
        }

        return $known;
    }

    /** @return array{array<int, DefinitionPath>, array<int, MigrationElement>, array<int, DefinitionJson>} all by the numbers, in their order */
    private function files(TypeName $type, DefinitionDirectory $directory, DefinitionPaths $there): array
    {
        $paths = $files = $texts = [];

        foreach ($there as $path) {
            $json = $path->kind === DefinitionKind::Migration && str_starts_with($path->name, $type->value . '/') ? $directory->read($path) : null;

            if ($json === null) {
                continue;
            }

            try {
                $file = $this->readFile->migration(new SentFile($path, $json));
            } catch (MigrationNotValid|DefinitionNotValid $refusal) {
                throw DirectoryNotUsable::notValid($path, $refusal->findings);
            }

            if (isset($paths[$file->number])) {
                throw DirectoryNotUsable::at($path->value, \sprintf('%s has the same number, and nobody can tell which comes first.', $paths[$file->number]->value));
            }

            $paths[$file->number] = $path;
            $files[$file->number] = MigrationElement::ofFile($file);
            $texts[$file->number] = $json;
        }

        ksort($files);

        return [$paths, $files, $texts];
    }

    /** @return array{list<MigrationElement>, list<DefinitionJson>} what the type was before each migration, and the migration. Without lookups, which belong to the objects of the store */
    private function elements(StoredType $type): array
    {
        $elements = $jsons = [];

        foreach ($type->migrations as $one) {
            try {
                $from = $this->parser->parse($one->from->text)->withLookups(new Lookups());
                $request = $this->documents->parse($one->request->text);
            } catch (DefinitionNotValid|MigrationNotValid $refusal) {
                throw StoreRefused::newer($type->name->value, $refusal);
            }

            $to = $request->definition->withLookups(new Lookups());
            $elements[] = new MigrationElement($from, null);
            $jsons[] = new DefinitionJson($this->parser->write($from));
            $elements[] = new MigrationElement($to, $request->steps);
            $jsons[] = new DefinitionJson($this->documents->write(new MigrationRequest($to, $request->steps, false)));
        }

        return [$elements, $jsons];
    }
}
