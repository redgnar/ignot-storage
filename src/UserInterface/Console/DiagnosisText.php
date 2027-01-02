<?php

declare(strict_types=1);

namespace App\UserInterface\Console;

use App\Application\Diagnostics\Advice\AdviseOnType;
use App\Application\Diagnostics\Advice\ListAdvice;
use App\Application\Diagnostics\Advice\Obstacle;
use App\Application\Diagnostics\Advice\SlowList;
use App\Application\Diagnostics\Advice\TypeAdvice;
use App\Application\Diagnostics\CountedShape;
use App\Application\Diagnostics\CountLists;
use App\Application\Diagnostics\Diagnosis;
use App\Application\Diagnostics\StoreCommand;
use App\Application\Diagnostics\Trouble;
use App\Application\Diagnostics\TroubleKind;
use App\Domain\Types\ComparedFields;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Lookup;
use App\Domain\Types\Lookups;

/** A diagnosis in sentences. */
final class DiagnosisText
{
    public static function of(Diagnosis $diagnosis): string
    {
        $paragraphs = [
            ...self::troubles($diagnosis),
            ...self::slow($diagnosis->types),
            ...self::unused($diagnosis->types),
            ...self::requests($diagnosis->types),
        ];

        if ($paragraphs === []) {
            $paragraphs[] = 'There is nothing to do.';
        }

        $paragraphs[] = implode("\n", [...self::counted($diagnosis->types), ...self::notKnown($diagnosis)]);

        return implode("\n\n", array_filter($paragraphs, static fn(string $one): bool => $one !== ''));
    }

    /** @return list<string> */
    private static function troubles(Diagnosis $diagnosis): array
    {
        return $diagnosis->troubles === [] ? [] : [self::list('This does not work:', array_map(static fn(Trouble $one): string => self::trouble($one, $diagnosis->at), $diagnosis->troubles))];
    }

    private static function trouble(Trouble $trouble, \DateTimeImmutable $now): string
    {
        if ($trouble->migration !== null) {
            $name = \sprintf('the migration %s, sent %s ago,', $trouble->migration->id->value, Words::since($trouble->migration->created, $now));

            return \sprintf($trouble->kind === TroubleKind::MigrationBlocked
                ? '%s: %s is blocked, and nobody can write until it is abandoned. GET /types/%1$s/migrations/%3$s says why.'
                : '%s: %s breaks off whenever it is tried. GET /types/%1$s/migrations/%3$s says why.', $trouble->migration->type->value, $name, $trouble->migration->id->value);
        }

        $command = $trouble->command->value ?? '';
        $last = $trouble->since === null ? 'has never run' : \sprintf('ran last %s ago', Words::since($trouble->since, $now));

        return $trouble->kind === TroubleKind::RunFailed
            ? \sprintf('%s failed or found something when it %s. Run it to see what.', $command, $last)
            : \sprintf('%s %s. %s', $command, $last, match ($trouble->command) {
                StoreCommand::RefreshTables => 'The database may choose the wrong index by old statistics. Run it once a night.',
                StoreCommand::CheckTypes => 'Nobody would notice a table that is not as it should be. Run it once a day.',
                StoreCommand::CheckFiles => 'Nobody would notice a file that is lost. Run it once a day.',
                StoreCommand::PurgeFiles => 'Files that were removed are still in the storage. Run it every few minutes.',
                StoreCommand::PurgeAccessTokens => \sprintf('Tokens that have ended are still there: %s%s. Run it once a night.', Words::number($trouble->waiting), $trouble->waiting < 1000 ? '' : ' or more'),
                StoreCommand::RunMigrations => \sprintf('Migrations that wait for it: %d. Run it every minute, or keep it running with --watch.', $trouble->waiting),
                default => 'The numbers of migrations and files at /metrics are old. RoadRunner should keep it running.',
            });
    }

    /**
     * @param list<TypeAdvice> $types
     *
     * @return list<string>
     */
    private static function slow(array $types): array
    {
        $all = [];

        foreach ($types as $type) {
            foreach ($type->slow as $slow) {
                $all[] = [$slow->list->total, \sprintf("%s: %s\n  %s", $type->type->value, self::facts($slow->list), self::advice($slow))];
            }
        }

        usort($all, static fn(array $one, array $other): int => $other[0] <=> $one[0]);

        return $all === [] ? [] : [self::list('These lists are slow, the most expensive first:', array_column($all, 1))];
    }

    private static function facts(CountedShape $list): string
    {
        $shape = $list->shape;

        return \sprintf(
            '%s%s, in the order of %s. It took %s typically and %s at most, %s, %s in all.',
            $shape->filter === null ? 'no filter' : $shape->filter->toString(),
            $shape->profile === null ? '' : \sprintf(', and by a profile %s', $shape->profile->toString()),
            $shape->sort->value ?? 'the ids',
            Words::seconds($list->typical),
            Words::seconds($list->longest),
            Words::times($list->calls),
            Words::seconds($list->total),
        );
    }

    private static function advice(SlowList $slow): string
    {
        return $slow->advice->lookup === null ? self::reason($slow->advice) : \sprintf('It needs a lookup of %s, which is in the request below.', self::lookup($slow->advice->lookup));
    }

    private static function reason(ListAdvice $advice): string
    {
        return match ($advice->obstacle) {
            Obstacle::ServedAlready => 'By the definition of the type it has the index it needs. app:types:check tells whether that is missing in the database. If not, the statistics are old, or the database has too much to do or too little memory.',
            Obstacle::FewObjects => \sprintf('There are fewer than %s objects, so no lookup is missing. The database is slow for another reason.', Words::number(AdviseOnType::FEW_OBJECTS)),
            Obstacle::InsideAPart => \sprintf('No lookup serves it as a whole: "%s" is inside a structure or a list, and a lookup has only fields of the type itself.', $advice->condition),
            Obstacle::PartOfAText => \sprintf('No index finds a part of a text, so "%s" reads the texts one after another. Another condition on a filterable field that few objects meet makes it faster, and so does the order of the ids, on MariaDB above all.', $advice->condition),
            Obstacle::NotOneValue => \sprintf('No lookup serves it as a whole: it finds objects by one value of each field, and "%s" is another condition.', $advice->condition),
            Obstacle::RangeInOtherOrder => \sprintf('No lookup serves it as a whole: "%s" is a range, and the list is in another order. In the order of that field it could be fast.', $advice->condition),
            Obstacle::TooManyFields => \sprintf('No lookup serves it as a whole: it compares more than %d fields with one value.', ComparedFields::MAX),
            Obstacle::TooLong => \sprintf('No lookup is possible: its fields can have more than %d characters together.', Lookups::MAX_CHARACTERS),
            Obstacle::NoRoom => \sprintf('It needs a lookup, and the type would have more than %d. Give up one that matters less.', Lookups::MAX),
            default => 'The type is being migrated, and its lookups cannot be changed. Look again afterwards.',
        };
    }

    /**
     * @param list<TypeAdvice> $types
     *
     * @return list<string>
     */
    private static function unused(array $types): array
    {
        $lines = [];

        foreach ($types as $type) {
            foreach ($type->unusedLookups as $lookup) {
                $lines[] = \sprintf('%s: the lookup of %s. The request below leaves it out.', $type->type->value, self::lookup($lookup));
            }

            if ($type->unusedFields !== []) {
                $lines[] = \sprintf('%s: "filterable" of %s. Without it, PUT /types/%1$s makes them cheaper to write, and refuses lists that compare them.', $type->type->value, Words::and(array_map(static fn(FieldPath $one): string => $one->value, $type->unusedFields)));
            }

            if ($type->unusedSearchable !== []) {
                $lines[] = \sprintf('%s: "searchable" of %s. Without it, PUT /types/%1$s makes them cheaper to write, and refuses a "contains" on them.', $type->type->value, Words::and(array_map(static fn(FieldPath $one): string => $one->value, $type->unusedSearchable)));
            }
        }

        return $lines === [] ? [] : [self::list(\sprintf('No list has used these for %d days, and every write pays for them:', CountLists::DAYS), $lines)];
    }

    /**
     * @param list<TypeAdvice> $types
     *
     * @return list<string>
     */
    private static function requests(array $types): array
    {
        $requests = [];

        foreach ($types as $type) {
            if ($type->toSend !== null) {
                $requests[] = \sprintf("PUT %s\n%s", LookupJson::path($type->type), json_encode(LookupJson::all($type->toSend), \JSON_THROW_ON_ERROR));
            }
        }

        return $requests === [] ? [] : ["To be sent to the management door. Each has all the lookups of its type:\n\n" . implode("\n\n", $requests)];
    }

    /**
     * @param list<TypeAdvice> $types
     *
     * @return list<string>
     */
    private static function counted(array $types): array
    {
        $lists = array_merge(...array_map(static fn(TypeAdvice $type): array => $type->lists, $types));
        $tooFew = array_sum(array_map(static fn(TypeAdvice $type): int => $type->tooFew, $types));

        if ($lists === []) {
            return [array_any($types, static fn(TypeAdvice $type): bool => $type->countedSince !== null)
                ? \sprintf('No list has been counted in the last %d days, or none since the lookups of its type changed.', CountLists::DAYS)
                : 'No list has been counted yet.'];
        }

        $calls = array_sum(array_map(static fn(CountedShape $one): int => $one->calls, $lists));
        $slowest = max(array_map(static fn(CountedShape $one): float => $one->typical, $lists));

        return [
            \sprintf('Lists were read %s in the last %d days or so. The slowest of %s typically took %s.', Words::times($calls), CountLists::DAYS, \count($lists) === 1 ? 'one kind' : Words::number(\count($lists)) . ' kinds', Words::seconds($slowest)),
            ...$tooFew === 0 ? [] : [\sprintf('%s slow, but read fewer than %d times, which is too few to tell from a cold start.', $tooFew === 1 ? 'Another one was' : Words::number($tooFew) . ' others were', AdviseOnType::LEAST_CALLS)],
        ];
    }

    /** @return list<string> */
    private static function notKnown(Diagnosis $diagnosis): array
    {
        $types = [];

        foreach ($diagnosis->types as $type) {
            $from = max($type->lookupUseKnown, $type->fieldUseKnown);

            if ($from > $diagnosis->at) {
                $types[] = \sprintf('%s from %s', $type->type->value, $from->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d'));
            }
        }

        return $types === [] ? [] : [\sprintf('Which lookups and filterable fields nobody uses can be said after %d days of counting: of %s on.', CountLists::DAYS, implode(', ', $types))];
    }

    private static function lookup(Lookup $lookup): string
    {
        $equal = Words::and(array_map(static fn(FieldName $name): string => $name->value, iterator_to_array($lookup->equal, false)));

        return $lookup->sort === null ? $equal : \sprintf('%s in the order of %s', $equal, $lookup->sort->value);
    }

    /** @param list<string> $lines */
    private static function list(string $title, array $lines): string
    {
        return $title . "\n" . implode("\n", array_map(static fn(string $line): string => '- ' . $line, $lines));
    }
}
