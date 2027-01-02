<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\Document\ProfileDocument;
use App\Domain\Access\Exception\ProfileNotValid;
use App\Domain\Migrations\Document\MigrationDocuments;
use App\Domain\Migrations\Exception\MigrationNotValid;
use App\Domain\Types\Exception\DefinitionNotValid;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;
use Ingot\JsonPointer;

/** Reads one file as if it were sent alone. */
final readonly class ReadFile
{
    public function __construct(private TypeDefinitionParser $parser, private AccessDocuments $documents, private MigrationDocuments $migrations) {}

    /** @throws DefinitionNotValid */
    public function type(SentFile $file): TypeDefinition
    {
        return $this->definition($file, new TypeName($file->path->name));
    }

    /** @throws ProfileNotValid */
    public function profile(SentFile $file): ProfileDocument
    {
        $wrong = self::tooLarge($file, AccessDocuments::MAX_PROFILE_BYTES);

        return $wrong === null ? $this->documents->profile($file->definition->text) : throw new ProfileNotValid($wrong);
    }

    /**
     * @throws DefinitionNotValid
     * @throws MigrationNotValid
     */
    public function migration(SentFile $file): SentMigration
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

    private static function one(string $pointer, string $code, string $message, mixed $input): ErrorReport
    {
        return ErrorReport::of(new MappingError(JsonPointer::fromString($pointer), $code, $message, $input));
    }
}
