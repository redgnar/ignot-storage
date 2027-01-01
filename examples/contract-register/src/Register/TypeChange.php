<?php

declare(strict_types=1);

namespace ContractRegister\Register;

/** One file of changes/: a definition alone is a change in place, and one with steps a migration. */
final readonly class TypeChange
{
    /** @param array<mixed>|null $migration what is sent to the store, null for a change in place */
    private function __construct(public string $type, public string $definition, public ?array $migration) {}

    /** @return list<self> in the order they are made */
    public static function all(string $directory): array
    {
        $files = glob($directory . '/*.json');

        return array_map(static function (string $file): self {
            $document = json_decode((string) file_get_contents($file), true, flags: \JSON_THROW_ON_ERROR);
            $definition = \is_array($document) ? $document['definition'] ?? $document : [];
            \assert(\is_array($document) && \is_array($definition) && \is_string($definition['name'] ?? null));

            return new self($definition['name'], json_encode($definition, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE), isset($document['steps']) ? $document : null);
        }, $files === false ? [] : $files);
    }
}
