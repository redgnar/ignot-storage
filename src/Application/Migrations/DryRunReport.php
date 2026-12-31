<?php

declare(strict_types=1);

namespace App\Application\Migrations;

use App\Application\Access\AffectedProfiles;
use App\Domain\Migrations\MigratedObject;
use App\Domain\Objects\ObjectId;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;

/** Counts what would become of the objects, and names the first that do not pass. It holds none of their values. */
final class DryRunReport
{
    public const int NAMED = 20;

    public const int FINDINGS_OF_ONE = 10;

    public private(set) int $passed = 0;

    public private(set) int $failed = 0;

    /** Whether there are objects nobody looked at. */
    public private(set) bool $more = false;

    /** @var list<FailedObject> */
    public private(set) array $failedObjects = [];

    /** @var array<string, int> how many of the objects that pass lose a value that does not fit, by the field */
    public private(set) array $emptied = [];

    /** @var array<string, array<string, int>> how many objects, by the field and by the code */
    private array $findings = [];

    public function __construct(public readonly AffectedProfiles $profiles) {}

    /** @param list<MappingError> $others what is wrong beside what its content says */
    public function add(ObjectId $id, MigratedObject $object, array $others): void
    {
        $findings = [...$object->findings->errors, ...$others];

        if ($findings === []) {
            ++$this->passed;

            foreach ($object->emptied as $path) {
                $this->emptied[$path->value] = ($this->emptied[$path->value] ?? 0) + 1;
            }

            return;
        }

        if (++$this->failed <= self::NAMED) {
            $this->failedObjects[] = new FailedObject($id, ErrorReport::of(...\array_slice($findings, 0, self::FINDINGS_OF_ONE)));
        }

        $counted = [];

        foreach ($findings as $finding) {
            // The entries of a list count as one field.
            $counted[implode('.', array_filter($finding->pointer->segments, static fn(string $one): bool => !ctype_digit($one)))][$finding->code] = true;
        }

        foreach ($counted as $field => $codes) {
            foreach (array_keys($codes) as $code) {
                $this->findings[$field][$code] = ($this->findings[$field][$code] ?? 0) + 1;
            }
        }
    }

    public function stopBeforeTheEnd(): void
    {
        $this->more = true;
    }

    public function lookedAt(): int
    {
        return $this->passed + $this->failed;
    }

    /** @return list<FindingCount> the most frequent first */
    public function findings(): array
    {
        $counts = [];

        foreach ($this->findings as $field => $codes) {
            foreach ($codes as $code => $objects) {
                $counts[] = new FindingCount($field, $code, $objects);
            }
        }

        usort($counts, static fn(FindingCount $one, FindingCount $other): int => $other->objects <=> $one->objects);

        return $counts;
    }
}
