<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\ObjectContentParser;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectKey;
use App\Domain\Types\TypeName;
use Ingot\Error\ErrorReport;

/** What is wrong with the contents of several objects. */
final readonly class ObjectFindings
{
    /** @var array<string, array<string, ErrorReport>> by type and id */
    private array $reports;

    public function __construct(ObjectFinding ...$findings)
    {
        $reports = [];

        foreach ($findings as $finding) {
            [$type, $id] = [$finding->key->type->value, $finding->key->id->value];
            $errors = [...($reports[$type][$id] ?? ErrorReport::none())->errors, ...$finding->report->errors];
            $reports[$type][$id] = ErrorReport::of(...\array_slice($errors, 0, ObjectContentParser::MAX_FINDINGS));
        }

        $this->reports = $reports;
    }

    public function of(TypeName $type, ObjectId $id): ErrorReport
    {
        return $this->reports[$type->value][$id->value] ?? ErrorReport::none();
    }

    public function areNone(): bool
    {
        return array_all($this->reports, static fn(array $reports): bool => array_all($reports, static fn(ErrorReport $report): bool => $report->isEmpty()));
    }

    public function with(self $others): self
    {
        $findings = [];

        foreach ([$this, $others] as $each) {
            foreach ($each->reports as $type => $reports) {
                foreach ($reports as $id => $report) {
                    $findings[] = new ObjectFinding(new ObjectKey(new TypeName($type), new ObjectId($id)), $report);
                }
            }
        }

        return new self(...$findings);
    }
}
