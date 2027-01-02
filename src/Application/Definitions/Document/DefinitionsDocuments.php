<?php

declare(strict_types=1);

namespace App\Application\Definitions\Document;

use App\Application\Definitions\DefinitionJson;
use App\Application\Definitions\DefinitionKind;
use App\Application\Definitions\DefinitionPath;
use App\Application\Definitions\Exception\DefinitionsNotValid;
use App\Application\Definitions\SentFile;
use App\Application\Definitions\SentFiles;
use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\Document\RepeatedKeys;
use Ingot\Error\MappingError;
use Ingot\Error\MappingFailed;
use Ingot\JsonPointer;
use Ingot\MapperBuilder;
use Ingot\Source;
use Ingot\TreeMapper;

final readonly class DefinitionsDocuments
{
    private TreeMapper $mapper;

    public function __construct()
    {
        $this->mapper = MapperBuilder::create()->withSchemaResolver(AccessDocuments::schemaOf(...))->build();
    }

    /** @throws DefinitionsNotValid when it is not a document with files */
    public function parse(string $json): SentFiles
    {
        $repeated = RepeatedKeys::check($json);

        if (!$repeated->isEmpty()) {
            throw new DefinitionsNotValid($repeated);
        }

        $sent = json_decode($json);
        $files = [];

        foreach (DefinitionKind::cases() as $kind) {
            $ofKind = $sent instanceof \stdClass ? $sent->{$kind->value} ?? null : null;

            if (!$sent instanceof \stdClass || !$ofKind instanceof \stdClass) {
                continue;
            }

            $sent->{$kind->value} = $kind === DefinitionKind::Migration
                // What is no directory stays, for the mapper to refuse.
                ? (object) array_map(static fn(mixed $ofType): mixed => $ofType instanceof \stdClass ? new \stdClass() : $ofType, (array) $ofKind)
                : new \stdClass();

            foreach ((array) $ofKind as $name => $definition) {
                if ($kind !== DefinitionKind::Migration) {
                    $files[] = self::file(new DefinitionPath($kind, (string) $name), $definition);
                } elseif ($definition instanceof \stdClass) {
                    foreach ((array) $definition as $file => $migration) {
                        $files[] = self::file(DefinitionPath::migration((string) $name, (string) $file), $migration);
                    }
                }
            }
        }

        try {
            $this->mapper->map(DefinitionsDocument::class, $sent instanceof \stdClass ? Source::array($sent) : Source::json($json));
        } catch (MappingFailed $refusal) {
            throw new DefinitionsNotValid($refusal->report());
        }

        return new SentFiles(...$files);
    }

    private static function file(DefinitionPath $path, mixed $definition): SentFile
    {
        $endless = self::endless($definition, JsonPointer::root());

        return $endless === null
            ? new SentFile($path, new DefinitionJson(json_encode($definition, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES)))
            : new SentFile($path, new DefinitionJson('null'), new MappingError($endless, 'definition.number_too_large', 'The number is too large to be kept.'));
    }

    /** @return JsonPointer|null where the first number is that PHP has read as an infinite one, and cannot write */
    private static function endless(mixed $value, JsonPointer $at): ?JsonPointer
    {
        if (\is_float($value)) {
            return is_finite($value) ? null : $at;
        }

        foreach ($value instanceof \stdClass || \is_array($value) ? (array) $value : [] as $name => $member) {
            $found = self::endless($member, $at->append($name));

            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }
}
