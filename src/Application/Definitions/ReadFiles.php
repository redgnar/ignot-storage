<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\Exception\ProfileNotValid;
use App\Domain\Access\ProfileName;
use App\Domain\Types\Exception\DefinitionNotValid;
use App\Domain\Types\Exception\NameNotValid;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeRepository;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;
use Ingot\JsonPointer;

/** Reads each file as if it were sent alone. */
final readonly class ReadFiles
{
    public function __construct(private TypeRepository $types, private TypeDefinitionParser $parser, private AccessDocuments $documents) {}

    public function __invoke(SentFiles $files): FilesRead
    {
        $types = $profiles = $unread = $about = [];
        $findings = new DefinitionFindings();

        foreach ($files as $file) {
            $about[$file->path->value] = true;

            try {
                if ($file->path->kind === DefinitionKind::Type) {
                    $types[] = $this->type($file);
                } else {
                    $profiles[new ProfileName($file->path->name)->value] = $this->documents->profile(self::text($file, AccessDocuments::MAX_PROFILE_BYTES));
                }
            } catch (NameNotValid $refusal) {
                $findings = $findings->and(DefinitionFindings::at($file->path, self::one('', 'definition.file_name', 'A file has the name of what it defines: ' . $refusal->getMessage(), $file->path->name)));
            } catch (ProfileNotValid $refusal) {
                $findings = $findings->and(DefinitionFindings::at($file->path, $refusal->findings));
            } catch (DefinitionNotValid $refusal) {
                $findings = $findings->and(DefinitionFindings::at($file->path, $refusal->findings));
                $unread[] = $file->path->name;
            }
        }

        return new FilesRead(new WantedTypes(...$types), $profiles, $findings, $unread, $about);
    }

    /** @throws DefinitionNotValid */
    private function type(SentFile $file): WantedType
    {
        $name = new TypeName($file->path->name);
        $definition = $this->parser->parse(self::text($file, TypeDefinitionParser::MAX_BYTES));

        if ($definition->name->value !== $name->value) {
            throw new DefinitionNotValid(self::one('/name', 'definition.other_name', \sprintf('The file is that of "%s".', $name->value), $definition->name->value));
        }

        return WantedType::of($file->path, $definition, $file->definition->decidesLookups(), $this->types->find($name));
    }

    /**
     * @throws DefinitionNotValid
     * @throws ProfileNotValid
     */
    private static function text(SentFile $file, int $maxBytes): string
    {
        if (\strlen($file->definition->text) <= $maxBytes) {
            return $file->definition->text;
        }

        $finding = self::one('', 'definition.too_large', \sprintf('It has at most %d bytes.', $maxBytes), \strlen($file->definition->text));

        throw $file->path->kind === DefinitionKind::Type ? new DefinitionNotValid($finding) : new ProfileNotValid($finding);
    }

    private static function one(string $pointer, string $code, string $message, mixed $input): ErrorReport
    {
        return ErrorReport::of(new MappingError(JsonPointer::fromString($pointer), $code, $message, $input));
    }
}
