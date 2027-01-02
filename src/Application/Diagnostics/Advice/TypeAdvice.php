<?php

declare(strict_types=1);

namespace App\Application\Diagnostics\Advice;

use App\Application\Diagnostics\CountedShape;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Lookups;
use App\Domain\Types\TypeName;

/** What can be said of the lists of a type. */
final readonly class TypeAdvice
{
    /**
     * @param list<CountedShape> $lists that can be asked for now and were since the lookups changed
     * @param list<SlowList> $slow the most expensive first
     * @param int $tooFew how many others were slow, and were asked for too few times to tell
     * @param Lookups $unusedLookups nobody used
     * @param list<FieldPath> $unusedFields that are filterable, and nobody and nothing uses that
     * @param list<FieldPath> $unusedSearchable that are searchable, and nobody searches
     * @param Lookups|null $toSend all the type should have from now on, null when it has them
     * @param \DateTimeImmutable|null $lookupUseKnown from when on it can be said which lookups nobody uses, null when no list was counted
     * @param \DateTimeImmutable|null $fieldUseKnown the same of its fields
     */
    public function __construct(
        public TypeName $type,
        public ?\DateTimeImmutable $countedSince,
        public array $lists,
        public array $slow,
        public int $tooFew,
        public Lookups $unusedLookups,
        public array $unusedFields,
        public array $unusedSearchable,
        public ?Lookups $toSend,
        public ?\DateTimeImmutable $lookupUseKnown,
        public ?\DateTimeImmutable $fieldUseKnown,
    ) {}
}
