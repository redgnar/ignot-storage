<?php

declare(strict_types=1);

namespace App\Application\Definitions;

/** Which files of a type are done. */
final readonly class DoneFiles
{
    /**
     * @param int|null $last the number of the last one, null when none is
     * @param list<int> $skipped the numbers of migrations between two that are done one after the other
     * @param list<string> $others the steps of migrations after the last one, which no file leads to
     */
    private function __construct(public ?int $last, public array $skipped, private array $others) {}

    /**
     * @param list<MigrationElement> $passed what the type went through, the oldest first
     * @param array<int, MigrationElement> $files by their numbers, in their order
     */
    public static function of(array $passed, array $files): self
    {
        $newest = array_find_key(array_reverse($passed, true), static fn(MigrationElement $one): bool => self::leadingTo($one, $files) !== []);

        if ($newest === null) {
            return new self(null, [], self::stepsOf($passed));
        }

        $before = \array_slice($passed, 0, $newest);
        $candidates = array_keys(self::leadingTo($passed[$newest], $files));
        $last = $candidates[\count($candidates) - 1];
        $known = [];

        // Without a migration somebody defined it as a whole, and everything that leads there is behind it.
        if (self::stepsOf([...$before, $passed[$newest]]) !== []) {
            foreach ($candidates as $number) {
                $row = MigrationElement::inBoth($before, self::until($files, $number), self::haveOneDefinition(...));

                if ($number === $candidates[0] || \count($row) > \count($known)) {
                    [$last, $known] = [$number, $row];
                }
            }
        }

        $known[$newest] = $last;

        return new self($last, self::skippedBetween($known, $passed, $files), self::stepsOf(\array_slice($passed, $newest + 1)));
    }

    /** Whether a migration with the same steps is done, and led to something else than any file says. */
    public function hasOtherwise(MigrationElement $file): bool
    {
        return \in_array($file->steps, $this->others, true);
    }

    /**
     * @param array<int, int> $known
     * @param list<MigrationElement> $passed
     * @param array<int, MigrationElement> $files
     *
     * @return list<int>
     */
    private static function skippedBetween(array $known, array $passed, array $files): array
    {
        $skipped = [];
        $former = null;

        foreach ($known as $index => $number) {
            // Done otherwise than the file says, it can have done what the files before it say too.
            if ($former !== null && $passed[$index]->steps === $files[$number]->steps) {
                $between = array_filter($files, static fn(MigrationElement $one, int $at): bool => $at > $former && $at < $number && $one->steps !== null, \ARRAY_FILTER_USE_BOTH);
                array_push($skipped, ...array_keys($between));
            }

            $former = $number;
        }

        return $skipped;
    }

    /**
     * @param array<int, MigrationElement> $files
     *
     * @return array<int, MigrationElement>
     */
    private static function leadingTo(MigrationElement $one, array $files): array
    {
        return array_filter($files, static fn(MigrationElement $file): bool => self::haveOneDefinition($one, $file));
    }

    /**
     * @param array<int, MigrationElement> $files
     *
     * @return array<int, MigrationElement>
     */
    private static function until(array $files, int $number): array
    {
        return array_filter($files, static fn(int $one): bool => $one < $number, \ARRAY_FILTER_USE_KEY);
    }

    private static function haveOneDefinition(MigrationElement $one, MigrationElement $other): bool
    {
        return $one->definition === $other->definition;
    }

    /**
     * @param list<MigrationElement> $passed
     *
     * @return list<string>
     */
    private static function stepsOf(array $passed): array
    {
        return array_values(array_filter(array_map(static fn(MigrationElement $one): ?string => $one->steps, $passed), is_string(...)));
    }
}
