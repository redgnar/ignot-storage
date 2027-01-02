<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Application\Definitions\Exception\DirectoryNotUsable;
use App\Application\Definitions\Exception\StoreNotReached;
use App\Application\Definitions\Exception\StoreRefused;
use App\Application\Definitions\Port\DefinitionDirectories;
use App\Application\Definitions\Port\RemoteStores;
use App\Application\Types\TypeNames;
use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\Exception\ProfileNotValid;
use App\Domain\Types\Exception\DefinitionNotValid;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Lookups;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeDefinitionParser;

/** Writes what a store has defined into a directory. */
final readonly class ExportDefinitions
{
    public function __construct(
        private RemoteStores $stores,
        private DefinitionDirectories $directories,
        private TypeDefinitionParser $parser,
        private AccessDocuments $documents,
        private ExportMigrations $exportMigrations,
    ) {}

    /**
     * @param bool $withLookups whether those of the store are written, also over those of a file
     *
     * @throws DirectoryNotUsable also when a file that would have to change cannot be read. Then nothing is written
     * @throws StoreNotReached
     * @throws StoreRefused
     */
    public function __invoke(StoreAddress $address, DirectoryPath $path, bool $withLookups): ExportReport
    {
        $directory = $this->directories->at($path);
        $there = $directory->paths();
        $files = $changed = $left = $own = $lost = $migrating = [];

        foreach ($this->stores->at($address)->definitions() as $one) {
            $at = DefinitionPath::of($one->name);
            $files[] = $at;
            $present = $directory->read($at);

            if ($one instanceof StoredProfile) {
                if ($present === null || !$this->areSame($at, $one, $present)) {
                    $changed[] = [$at, $one->profile];
                }

                continue;
            }

            $export = $this->type($at, $one, $present, $withLookups);
            $left = [...$left, ...$export->leavesLookups ? [$one->name] : []];
            $own = [...$own, ...$export->keepsLookups ? [$one->name] : []];
            $lost = [...$lost, ...$export->losesLookups ? [$one->name] : []];

            if ($export->changed !== null) {
                $changed[] = [$at, $export->changed];
            }

            $migrations = ($this->exportMigrations)($one, $directory, $there);
            array_push($files, ...$migrations->known);

            foreach ($migrations->changed as $file) {
                $changed[] = [$file->path, $file->definition];
            }

            if ($one->isMigrating) {
                $migrating[] = $one->name;
            }
        }

        foreach ($changed as [$at, $definition]) {
            $directory->write($at, $definition);
        }

        $written = new DefinitionPaths(...array_column($changed, 0));

        return new ExportReport(
            $written,
            \count(new DefinitionPaths(...$files)->without($written)),
            $there->without(new DefinitionPaths(...$files)),
            new TypeNames(...$left),
            new TypeNames(...$own),
            new TypeNames(...$lost),
            new TypeNames(...$migrating),
        );
    }

    private function type(DefinitionPath $at, StoredType $stored, ?DefinitionJson $present, bool $withLookups): ExportedType
    {
        $ofStore = $this->read($stored);

        try {
            $file = $present === null ? null : $this->parser->parse($present->text);
        } catch (DefinitionNotValid $refusal) {
            throw DirectoryNotUsable::notValid($at, $refusal->findings);
        }

        $decides = !$withLookups && $file !== null && $present->decidesLookups();
        $lookups = match (true) {
            $withLookups => $ofStore->lookups,
            $decides => $file->lookups,
            default => new Lookups(),
        };
        $isLost = false;

        try {
            $exported = $ofStore->withLookups($lookups);
        } catch (ValueNotValid) {
            $isLost = true;
            $decides = false;
            $exported = $ofStore->withLookups($lookups = new Lookups());
        }

        $json = new DefinitionJson($this->parser->write($exported));

        return new ExportedType(
            $file?->equals($exported) === true ? null : ($decides ? $json->decidingLookups() : $json),
            !$withLookups && !$decides && \count($ofStore->lookups) > 0,
            $decides && !$lookups->equals($ofStore->lookups),
            $isLost,
        );
    }

    private function read(StoredType $stored): TypeDefinition
    {
        try {
            return $this->parser->parse($stored->definition->text);
        } catch (DefinitionNotValid $refusal) {
            throw StoreRefused::newer($stored->name->value, $refusal);
        }
    }

    private function areSame(DefinitionPath $at, StoredProfile $stored, DefinitionJson $present): bool
    {
        try {
            $file = $this->documents->profile($present->text);
        } catch (ProfileNotValid $refusal) {
            throw DirectoryNotUsable::notValid($at, $refusal->findings);
        }

        try {
            return $file->saysTheSameAs($this->documents->profile($stored->profile->text));
        } catch (ProfileNotValid $refusal) {
            throw StoreRefused::newer($stored->name->value, $refusal);
        }
    }
}
