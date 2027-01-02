<?php

declare(strict_types=1);

namespace App\Infrastructure\Definitions;

use App\Application\Definitions\DefinitionJson;
use App\Application\Definitions\DefinitionKind;
use App\Application\Definitions\DefinitionPath;
use App\Application\Definitions\DefinitionPaths;
use App\Application\Definitions\DirectoryPath;
use App\Application\Definitions\Exception\DirectoryNotUsable;
use App\Application\Definitions\Port\DefinitionDirectory;

final readonly class LocalDefinitionDirectory implements DefinitionDirectory
{
    public function __construct(private DirectoryPath $directory) {}

    public function paths(): DefinitionPaths
    {
        $paths = [];

        foreach (DefinitionKind::cases() as $kind) {
            $directory = $this->directory->value . '/' . $kind->value;

            foreach ($kind === DefinitionKind::Migration ? $this->directories($directory) : [''] as $within) {
                foreach ($this->files($directory . '/' . $within) as $file) {
                    $paths[] = new DefinitionPath($kind, $within . substr($file, 0, -\strlen(DefinitionPath::ENDING)));
                }
            }
        }

        return new DefinitionPaths(...$paths);
    }

    public function read(DefinitionPath $path): ?DefinitionJson
    {
        $file = $this->directory->value . '/' . $path->value;

        if (!file_exists($file)) {
            return null;
        }

        $text = @file_get_contents($file);

        return \is_string($text) ? new DefinitionJson($text) : throw self::failed($path->value);
    }

    public function write(DefinitionPath $path, DefinitionJson $definition): void
    {
        $file = $this->directory->value . '/' . $path->value;
        $directory = \dirname($file);

        if (!is_dir($directory) && !@mkdir($directory, recursive: true) && !is_dir($directory)) {
            throw self::failed(\dirname($path->value));
        }

        // The rename is what nobody can find half done. It works within one directory only.
        $beside = \sprintf('%s/.%s.%s', $directory, basename($file), bin2hex(random_bytes(4)));

        if (@file_put_contents($beside, self::pretty($definition)) === false || !@rename($beside, $file)) {
            $failure = self::failed($path->value);
            @unlink($beside);

            throw $failure;
        }
    }

    /** @return list<string> each with a slash at its end */
    private function directories(string $directory): array
    {
        $names = is_dir($directory) ? @scandir($directory) : [];

        return \is_array($names)
            ? array_values(array_map(static fn(string $name): string => $name . '/', array_filter($names, static fn(string $name): bool => !str_starts_with($name, '.') && is_dir($directory . '/' . $name))))
            : throw self::failed(basename($directory));
    }

    /** @return list<string> */
    private function files(string $directory): array
    {
        if (!is_dir($directory)) {
            return [];
        }

        $names = @scandir($directory);

        return \is_array($names)
            ? array_values(array_filter($names, static fn(string $name): bool => !str_starts_with($name, '.') && str_ends_with($name, DefinitionPath::ENDING) && !is_dir($directory . '/' . $name)))
            : throw self::failed(basename($directory));
    }

    /** With two spaces, as most editors and formatters write JSON. */
    private static function pretty(DefinitionJson $definition): string
    {
        $text = json_encode(json_decode($definition->text, flags: \JSON_THROW_ON_ERROR), \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_PRESERVE_ZERO_FRACTION | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);

        return preg_replace_callback('/^(?: {4})+/m', static fn(array $indent): string => substr($indent[0], 0, intdiv(\strlen($indent[0]), 2)), $text) . "\n";
    }

    private static function failed(string $path): DirectoryNotUsable
    {
        return DirectoryNotUsable::at($path, error_get_last()['message'] ?? 'It cannot be used.');
    }
}
