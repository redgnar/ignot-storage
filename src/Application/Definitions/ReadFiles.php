<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\Document\ProfileDocument;
use App\Domain\Access\Exception\ProfileNotValid;
use App\Domain\Access\ProfileName;
use App\Domain\Migrations\Document\MigrationDocuments;
use App\Domain\Migrations\Exception\MigrationNotValid;
use App\Domain\Types\Exception\DefinitionNotValid;
use App\Domain\Types\Exception\NameNotValid;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeRepository;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;
use Ingot\JsonPointer;

/** Reads each file as if it were sent alone. */
final readonly class ReadFiles
{
    public function __construct(private TypeRepository $types, private TypeDefinitionParser $parser, private AccessDocuments $documents, private MigrationDocuments $migrations) {}

    public function __invoke(SentFiles $files): FilesRead
    {
        $definitions = $profiles = $migrations = $unread = $about = [];
        $findings = new DefinitionFindings();

        foreach ($files as $file) {
            $about[$file->path->value] = true;

            if ($file->wrong !== null) {
                $findings = $findings->and(DefinitionFindings::at($file->path, ErrorReport::of($file->wrong)));
                $unread[] = $file->path;

                continue;
            }

            try {
                if ($file->path->kind === DefinitionKind::Type) {
                    $definitions[] = [$file, $this->type($file)];
                } elseif ($file->path->kind === DefinitionKind::Profile) {
                    $profiles[new ProfileName($file->path->name)->value] = $this->profile($file);
                } else {
                    $migration = $this->migration($file);
                    $type = $migration->definition->name->value;
                    $others = $migrations[$type] ?? new SentMigrations();
                    $taken = $others->at($migration->number);
                    $migrations[$type] = $others->and($migration);

                    if ($taken !== null) {
                        $findings = $findings->and(DefinitionFindings::at($file->path, self::one('', 'definition.same_number', \sprintf('%s has the same number, and nobody can tell which comes first.', $taken->path->value), $migration->number)));
                    }
                }
            } catch (NameNotValid $refusal) {
                $findings = $findings->and(DefinitionFindings::at($file->path, self::one('', 'definition.file_name', 'A file has the name of what it defines: ' . $refusal->getMessage(), $file->path->name)));
            } catch (ProfileNotValid|DefinitionNotValid|MigrationNotValid $refusal) {
                $findings = $findings->and(DefinitionFindings::at($file->path, $refusal->findings));
                $unread[] = $file->path;
            }
        }

        $unreadTypes = self::names($unread, DefinitionKind::Type);
        $unreadMigrations = array_map(static fn(string $name): string => explode('/', $name)[0], self::names($unread, DefinitionKind::Migration));
        $types = array_map(fn(array $one): WantedType => $this->wanted($one[0], $one[1], \in_array($one[1]->name->value, $unreadMigrations, true) ? null : $migrations[$one[1]->name->value] ?? new SentMigrations()), $definitions);

        foreach ($migrations as $type => $ofType) {
            if (!isset($about[DefinitionPath::of(new TypeName($type))->value])) {
                $findings = $findings->and(...array_map(
                    static fn(SentMigration $one): DefinitionFindings => DefinitionFindings::at($one->path, self::one('', 'definition.type_missing', \sprintf('There is no types/%s.json, which says what the type is in the end.', $type), $type)),
                    iterator_to_array($ofType),
                ));
            }
        }

        return new FilesRead(new WantedTypes(...$types), $profiles, $findings, $unreadTypes, $about);
    }

    /** @throws DefinitionNotValid */
    private function type(SentFile $file): TypeDefinition
    {
        return $this->definition($file, new TypeName($file->path->name));
    }

    private function wanted(SentFile $file, TypeDefinition $definition, ?SentMigrations $migrations): WantedType
    {
        $current = $this->types->find($definition->name);

        return new WantedType($file->path, $definition, $file->definition->decidesLookups(), $current?->isActive() === true ? $current : null, $migrations);
    }

    /** @throws ProfileNotValid */
    private function profile(SentFile $file): ProfileDocument
    {
        $wrong = self::tooLarge($file, AccessDocuments::MAX_PROFILE_BYTES);

        return $wrong === null ? $this->documents->profile($file->definition->text) : throw new ProfileNotValid($wrong);
    }

    /**
     * @throws DefinitionNotValid
     * @throws MigrationNotValid
     */
    private function migration(SentFile $file): SentMigration
    {
        $type = new TypeName(explode('/', $file->path->name)[0]);

        if (preg_match('/^\d{1,9}(?!\d)/', $file->path->file(), $number) !== 1) {
            throw new MigrationNotValid(self::one('', 'definition.file_name', 'The name of the file begins with its number, such as "01-signed-on".', $file->path->file()));
        }

        if (!$file->definition->isMigration()) {
            return new SentMigration($file->path, (int) $number[0], $this->definition($file, $type), null, $file->definition->decidesLookups());
        }

        $wrong = self::tooLarge($file, MigrationDocuments::MAX_BYTES);
        $request = $wrong === null ? $this->migrations->parse($file->definition->text) : throw new MigrationNotValid($wrong);

        if ($request->definition->name->value !== $type->value) {
            throw new MigrationNotValid(self::one('/definition/name', 'definition.other_name', \sprintf('The file is in the directory of "%s".', $type->value), $request->definition->name->value));
        }

        if ($request->dryRun) {
            throw new MigrationNotValid(self::one('/dry_run', 'definition.dry_run', 'A file says what is done. Whether it is only tried is for the command to say.', true));
        }

        return new SentMigration($file->path, (int) $number[0], $request->definition, $request, $file->definition->migrationDecidesLookups());
    }

    /** @throws DefinitionNotValid */
    private function definition(SentFile $file, TypeName $type): TypeDefinition
    {
        $wrong = self::tooLarge($file, TypeDefinitionParser::MAX_BYTES);
        $definition = $wrong === null ? $this->parser->parse($file->definition->text) : throw new DefinitionNotValid($wrong);

        return $definition->name->value === $type->value
            ? $definition
            : throw new DefinitionNotValid(self::one('/name', 'definition.other_name', \sprintf('The file is that of "%s".', $type->value), $definition->name->value));
    }

    private static function tooLarge(SentFile $file, int $maxBytes): ?ErrorReport
    {
        $bytes = \strlen($file->definition->text);

        return $bytes > $maxBytes ? self::one('', 'definition.too_large', \sprintf('It has at most %d bytes.', $maxBytes), $bytes) : null;
    }

    /**
     * @param list<DefinitionPath> $paths
     *
     * @return list<string>
     */
    private static function names(array $paths, DefinitionKind $kind): array
    {
        return array_values(array_map(static fn(DefinitionPath $path): string => $path->name, array_filter($paths, static fn(DefinitionPath $path): bool => $path->kind === $kind)));
    }

    private static function one(string $pointer, string $code, string $message, mixed $input): ErrorReport
    {
        return ErrorReport::of(new MappingError(JsonPointer::fromString($pointer), $code, $message, $input));
    }
}
