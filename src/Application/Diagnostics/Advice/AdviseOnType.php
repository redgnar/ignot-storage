<?php

declare(strict_types=1);

namespace App\Application\Diagnostics\Advice;

use App\Application\Diagnostics\CountedShape;
use App\Application\Diagnostics\CountedShapes;
use App\Application\Diagnostics\CountLists;
use App\Application\Diagnostics\Port\ListCounts;
use App\Application\Diagnostics\Port\StoredAmounts;
use App\Application\Diagnostics\Shape\ComparisonKind;
use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\Filter\FilterParser;
use App\Application\Objects\LocatedField;
use App\Domain\Access\ProfileRepository;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Field\ReferenceField;
use App\Domain\Types\Field\TextField;
use App\Domain\Types\Lookup;
use App\Domain\Types\Lookups;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinition;
use Psr\Clock\ClockInterface;

final readonly class AdviseOnType
{
    /** In seconds, of a typical list. */
    public const float SLOW = 0.2;

    /** With so many, one that began with empty caches and took a thousand times as long makes the typical time less than half as long again. */
    public const int LEAST_CALLS = 20;

    /** A database reads fewer than these from end to end in less time than is slow. */
    public const int FEW_OBJECTS = 10_000;

    public function __construct(private ListCounts $counts, private StoredAmounts $amounts, private ProfileRepository $profiles, private ClockInterface $clock) {}

    public function __invoke(Type $type): TypeAdvice
    {
        $definition = $type->definition;
        $now = $this->clock->now();
        $counted = $this->counts->of($type, $now->modify(\sprintf('-%d days', CountLists::DAYS)));
        $asked = array_values(array_filter(iterator_to_array($counted, false), static fn(CountedShape $one): bool => self::canBeAskedFor($one, $definition)));
        $lists = array_values(array_filter($asked, static fn(CountedShape $one): bool => $one->calls > 0));
        $slow = array_filter($lists, static fn(CountedShape $one): bool => $one->typical >= self::SLOW);
        $often = array_values(array_filter($slow, static fn(CountedShape $one): bool => $one->calls >= self::LEAST_CALLS));
        usort($often, static fn(CountedShape $one, CountedShape $other): int => [$other->total, $one->shape->key()] <=> [$one->total, $other->shape->key()]);

        $filters = $this->filtersOfProfiles($type);
        $lookupUseKnown = self::knownFrom($counted, $counted->timedSince);
        $fieldUseKnown = self::knownFrom($counted, $type->versionCreatedAt);
        $canTell = $type->migration === null;
        $unusedLookups = $canTell && $lookupUseKnown !== null && $lookupUseKnown <= $now ? self::unusedLookups($definition, $asked, $filters) : new Lookups();
        $isFieldUseKnown = $canTell && $fieldUseKnown !== null && $fieldUseKnown <= $now;

        $staying = array_values(array_filter(iterator_to_array($definition->lookups, false), static fn(Lookup $one): bool => !\in_array($one, iterator_to_array($unusedLookups, false), true)));
        [$slowLists, $lookups] = $this->advise($type, $often, $lists, $staying);

        return new TypeAdvice(
            $definition->name,
            $counted->since,
            $lists,
            $slowLists,
            \count($slow) - \count($often),
            $unusedLookups,
            $isFieldUseKnown ? self::unusedFields($definition, $asked, $filters) : [],
            $isFieldUseKnown ? self::unusedSearchable($definition, $asked, $filters) : [],
            $lookups->equals($definition->lookups) ? null : $lookups,
            $lookupUseKnown,
            $fieldUseKnown,
        );
    }

    /**
     * @param list<CountedShape> $often
     * @param list<CountedShape> $lists
     * @param list<Lookup> $staying
     *
     * @return array{list<SlowList>, Lookups}
     */
    private function advise(Type $type, array $often, array $lists, array $staying): array
    {
        $weights = [];

        foreach ($lists as $list) {
            foreach (FieldUses::compared($list->shape) as $one) {
                $weights[$one->field->value] = ($weights[$one->field->value] ?? 0.0) + ($one->kind === ComparisonKind::Equal ? $list->total : 0.0);
            }
        }

        $isSmall = $often !== [] && $this->amounts->objects($type, self::FEW_OBJECTS) < self::FEW_OBJECTS;
        $lookups = $staying;
        $slow = [];

        foreach ($often as $list) {
            $advice = match (true) {
                $type->migration !== null => ListAdvice::none(Obstacle::Migrating),
                $isSmall => ListAdvice::none(Obstacle::FewObjects),
                default => self::adviceFor($list, $type->definition, $staying, $lookups, $weights),
            };

            if ($advice->lookup !== null && !\in_array($advice->lookup, $lookups, true)) {
                $lookups[] = $advice->lookup;
            }

            $slow[] = new SlowList($list, $advice);
        }

        return [$slow, new Lookups(...$lookups)];
    }

    /**
     * @param list<Lookup> $present that the type has
     * @param list<Lookup> $lookups those, and what is proposed already
     * @param array<string, float> $weights
     */
    private static function adviceFor(CountedShape $list, TypeDefinition $definition, array $present, array $lookups, array $weights): ListAdvice
    {
        $need = LookupNeed::of($list->shape);

        if ($need instanceof ListAdvice) {
            return $need;
        }

        if ($need->isOfOneField() || $need->isOfOneObject($definition->unique) || array_any($present, $need->isServedBy(...))) {
            return ListAdvice::none(Obstacle::ServedAlready);
        }

        $proposed = array_find($lookups, $need->isServedBy(...));

        if ($proposed !== null) {
            return ListAdvice::add($proposed);
        }

        $lookup = $need->lookup($weights);

        try {
            new Lookups($lookup)->checkAgainst($definition->fields);
        } catch (ValueNotValid) {
            return ListAdvice::none(Obstacle::TooLong);
        }

        return \count($lookups) >= Lookups::MAX ? ListAdvice::none(Obstacle::NoRoom) : ListAdvice::add($lookup);
    }

    /** One that names a field that is gone, or that cannot be compared any more, is refused now. */
    private static function canBeAskedFor(CountedShape $one, TypeDefinition $definition): bool
    {
        $isThere = static function (string $path, ?ComparisonKind $kind) use ($definition): bool {
            $field = LocatedField::find($definition->fields, $path);

            return $field instanceof LocatedField && ($kind === null ? $field->field->filterable : $kind->isAllowedFor($field->field));
        };

        return ($one->shape->sort === null || $isThere($one->shape->sort->value, null))
            && array_all(FieldUses::compared($one->shape), static fn($condition): bool => $isThere($condition->field->value, $condition->kind));
    }

    /** @return \DateTimeImmutable|null when lists have been counted for long enough without a gap since the last thing that changed */
    private static function knownFrom(CountedShapes $counted, ?\DateTimeImmutable $changed): ?\DateTimeImmutable
    {
        return $counted->since === null ? null : max($counted->since, $counted->leftOut ?? $counted->since, $changed ?? $counted->since)->modify(\sprintf('+%d days', CountLists::DAYS));
    }

    /**
     * A list that compares only the first field is as fast by the index the field has anyway.
     *
     * @param list<CountedShape> $asked
     * @param list<list<string>> $filters
     */
    private static function unusedLookups(TypeDefinition $definition, array $asked, array $filters): Lookups
    {
        $unused = array_filter(iterator_to_array($definition->lookups, false), static function (Lookup $lookup) use ($definition, $asked, $filters): bool {
            $names = array_map(static fn(FieldName $name): string => $name->value, iterator_to_array($lookup->fields(), false));
            $first = array_shift($names);
            // What points at an object is looked for by the reference and the condition of a profile, and not counted.
            $isReference = array_any(iterator_to_array($definition->fields), static fn($field): bool => $field instanceof ReferenceField && $field->name->value === $first);

            foreach ($asked as $one) {
                $paths = FieldUses::of($one->shape);

                if (\in_array($first, $paths, true) && array_intersect($names, $paths) !== []) {
                    return false;
                }
            }

            return !$isReference || array_intersect($names, array_merge(...$filters)) === [];
        });

        return new Lookups(...$unused);
    }

    /**
     * @param list<CountedShape> $asked
     * @param list<list<string>> $filters
     *
     * @return list<FieldPath>
     */
    private static function unusedFields(TypeDefinition $definition, array $asked, array $filters): array
    {
        $used = array_merge(self::neededFilterable($definition), ...$filters, ...array_map(static fn(CountedShape $one): array => FieldUses::of($one->shape), $asked));
        $unused = [];

        foreach (LocatedField::all($definition->fields) as $located) {
            // Deleting an object and asking what points at it need every reference.
            if ($located->field->filterable && !$located->field instanceof ReferenceField && !\in_array($located->path(), $used, true)) {
                $unused[] = new FieldPath($located->path());
            }
        }

        return $unused;
    }

    /**
     * @param list<CountedShape> $asked
     * @param list<list<string>> $filters
     *
     * @return list<FieldPath>
     */
    private static function unusedSearchable(TypeDefinition $definition, array $asked, array $filters): array
    {
        $used = array_merge(...$filters, ...array_map(static fn(CountedShape $one): array => FieldUses::searched($one->shape), $asked));
        $searchable = array_filter([...LocatedField::all($definition->fields)], static fn(LocatedField $one): bool => $one->field instanceof TextField && $one->field->searchable && !\in_array($one->path(), $used, true));

        return array_map(static fn(LocatedField $one): FieldPath => new FieldPath($one->path()), array_values($searchable));
    }

    /** @return list<string> the fields that something in the definition itself needs to be filterable */
    private static function neededFilterable(TypeDefinition $definition): array
    {
        $needed = [];

        foreach ($definition->lookups as $lookup) {
            array_push($needed, ...$lookup->fields());
        }

        foreach ($definition->unique as $unique) {
            array_push($needed, ...$unique);
        }

        return array_map(static fn(FieldName $name): string => $name->value, $needed);
    }

    /** @return list<list<string>> the fields each of them names */
    private function filtersOfProfiles(Type $type): array
    {
        $filters = [];

        foreach ($this->profiles->withRuleFor($type->definition->name) as $profile) {
            $filter = $profile->types->of($type->definition->name)?->filter;
            $paths = [];

            try {
                if ($filter !== null) {
                    FilterParser::names($filter->expression, $type->definition->fields, static function (FieldPath $path) use (&$paths): bool {
                        $paths[] = $path->value;

                        return false;
                    });
                }
            } catch (QueryNotValid) {
                // It does not fit the type and opens nothing of it.
            }

            $filters[] = $paths;
        }

        return $filters;
    }
}
