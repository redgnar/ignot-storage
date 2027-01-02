<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Domain\Migrations\Steps;
use App\Domain\Types\Lookups;
use App\Domain\Types\TypeDefinition;

/** One thing a type goes through: a migration, or a definition it has without one. */
final readonly class MigrationElement
{
    /** Two that lead to the same definition have the same, whatever its lookups are. */
    public string $definition;

    /** Two that do the same have the same. Null when there was no migration. */
    public ?string $steps;

    /** @param Steps|null $steps null when there was no migration */
    public function __construct(TypeDefinition $definition, ?Steps $steps)
    {
        $this->definition = self::hash($definition->withLookups(new Lookups()));
        $this->steps = $steps === null ? null : self::hash($steps);
    }

    public static function ofFile(SentMigration $file): self
    {
        return new self($file->definition, $file->request?->steps);
    }

    /**
     * The longest row of them that is in the files too, in the same order. Of two that are as long, the one that begins earlier.
     *
     * @param list<self> $passed
     * @param array<int, self> $files by their numbers, in their order
     * @param \Closure(self, self): bool $goTogether
     *
     * @return array<int, int> the number of the file for the index of each that has one
     */
    public static function inBoth(array $passed, array $files, \Closure $goTogether): array
    {
        $numbers = array_keys($files);
        $files = array_values($files);
        $longest = array_fill(0, \count($passed) + 1, array_fill(0, \count($files) + 1, 0));

        for ($i = \count($passed) - 1; $i >= 0; --$i) {
            for ($j = \count($files) - 1; $j >= 0; --$j) {
                $longest[$i][$j] = $goTogether($passed[$i], $files[$j]) ? 1 + $longest[$i + 1][$j + 1] : max($longest[$i + 1][$j], $longest[$i][$j + 1]);
            }
        }

        $found = [];

        for ($i = $j = 0; $longest[$i][$j] > 0;) {
            if ($goTogether($passed[$i], $files[$j])) {
                $found[$i++] = $numbers[$j++];
            } elseif ($longest[$i][$j + 1] === $longest[$i][$j]) {
                ++$j;
            } else {
                ++$i;
            }
        }

        return $found;
    }

    private static function hash(object $one): string
    {
        return hash('xxh128', var_export($one, true));
    }
}
