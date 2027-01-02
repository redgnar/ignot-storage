<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Application\Access\AffectedProfiles;
use App\Application\Access\CheckProfile;
use App\Application\Access\RuleFit;
use App\Application\Objects\Port\PointingFieldReader;
use App\Application\Types\Port\TablesInspector;
use App\Application\Types\ReferencedTypes;
use App\Application\Types\TypeNames;
use App\Domain\Access\Document\ProfileDocument;
use App\Domain\Access\Profile;
use App\Domain\Access\ProfileName;
use App\Domain\Access\ProfileRepository;
use App\Domain\Access\ProfileRules;
use App\Domain\Access\TypeRule;
use App\Domain\Migrations\MigrationRepository;
use App\Domain\Objects\ExpectedRevision;
use App\Domain\Types\Change\Difference;
use App\Domain\Types\Exception\DefinitionNotValid;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeRepository;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;
use Ingot\JsonPointer;
use Psr\Clock\ClockInterface;

/** Says what has to be done so that the store has what the files say, and everything that is in the way. Nothing is changed. */
final readonly class PlanDefinitions
{
    public function __construct(
        private DefinedNames $names,
        private TypeRepository $types,
        private PointingFieldReader $pointingFields,
        private TablesInspector $tables,
        private MigrationRepository $migrations,
        private ProfileRepository $profiles,
        private ReadFiles $readFiles,
        private OrderTypes $orderTypes,
        private ClockInterface $clock,
    ) {}

    public function __invoke(SentFiles $files): DefinitionsPlan
    {
        $read = ($this->readFiles)($files);
        $planned = new PlannedTypes($this->types, $this->pointingFields);

        foreach ($read->types as $one) {
            $planned->plan($one->done($this->types->nextId(), $this->clock->now()));
        }

        $findings = $read->findings->and(...array_map(fn(WantedType $one): DefinitionFindings => $this->findingsOf($one, $planned, $read->unread), iterator_to_array($read->types)));
        $saves = [];

        foreach ($read->profiles as $name => $document) {
            $profile = new ProfileName($name);
            $wrong = self::butAbout($read->unread, ProfileRules::check($document)->merge(new CheckProfile($planned)($document)));
            $findings = $findings->and(DefinitionFindings::at(DefinitionPath::of($profile), $wrong));
            $stored = $this->profiles->find($profile);

            if ($stored === null || !ProfileDocument::of($stored)->saysTheSameAs($document) || !self::fits($stored, $planned)) {
                $saves[] = new SaveProfileStep($profile, new ExpectedRevision($stored->revision->value ?? 0));
            }
        }

        $steps = \count($findings) > 0 ? $findings : ($this->orderTypes)($read->types);

        return new DefinitionsPlan(
            $steps instanceof PlanSteps ? new PlanSteps(...$steps, ...$this->unfinished($read->types), ...$saves) : new PlanSteps(),
            $read->types->names(static fn(WantedType $one): bool => !$one->isTheFile),
            $read->types->names(static fn(WantedType $one): bool => $one->losesLookups),
            new TypeNames(...array_filter(iterator_to_array($this->names->types(), false), static fn(TypeName $name): bool => !$read->isAbout($name))),
            new ProfileNames(...array_filter(iterator_to_array($this->names->profiles(), false), static fn(ProfileName $name): bool => !$read->isAbout($name))),
            $steps instanceof DefinitionFindings ? $steps : new DefinitionFindings(),
        );
    }

    /** @param list<string> $unread types nobody knows enough of to say that they are not there */
    private function findingsOf(WantedType $one, PlannedTypes $planned, array $unread): DefinitionFindings
    {
        $report = ErrorReport::of(...array_map(static fn(Difference $difference): MappingError => $difference->finding(), iterator_to_array($one->differences()->needingMigration(), false)));

        if ($one->current?->migration !== null) {
            $report = $report->merge(ErrorReport::of(new MappingError(JsonPointer::root(), 'definition.migrating', 'The type is being migrated. Plan again when that is over.')));
        }

        $references = new ReferencedTypes($planned, $planned);

        foreach ([$references->check(...), $references->checkDependents(...)] as $check) {
            try {
                $check($one->definition);
            } catch (DefinitionNotValid $refusal) {
                $report = $report->merge(ErrorReport::of(...array_filter($refusal->findings->errors, static fn(MappingError $error): bool => $error->code !== 'definition.unknown_type' || !\in_array($error->input, $unread, true))));
            }
        }

        return DefinitionFindings::at($one->file, $report);
    }

    /** @return list<ChangeTypeStep> for types whose change or definition broke off. Sent again, it is finished */
    private function unfinished(WantedTypes $types): array
    {
        $steps = [];

        foreach ($types as $one) {
            if ($one->current !== null && \count($one->differences()) === 0 && \count(iterator_to_array($this->tables->inspect($one->definition->name, $one->current, $this->migrations->ofType($one->current)))) > 0) {
                $steps[] = new ChangeTypeStep($one->definition, $one->current->version, $one->differences(), new AffectedProfiles(), $one->isTheFile);
            }
        }

        return $steps;
    }

    /** @param list<string> $unread */
    private static function butAbout(array $unread, ErrorReport $report): ErrorReport
    {
        return ErrorReport::of(...array_filter($report->errors, static fn(MappingError $error): bool => match ($error->pointer->segments[0] ?? null) {
            'types' => !\in_array($error->pointer->segments[1] ?? '', $unread, true),
            // Another filter may use it.
            'parameters' => $unread === [] || $error->code !== 'profile.unused_parameter',
            default => true,
        }));
    }

    /** Whether what is stored still opens every type it has a rule for. */
    private static function fits(Profile $profile, PlannedTypes $planned): bool
    {
        return array_all(iterator_to_array($profile->types), static function (TypeRule $rule) use ($planned): bool {
            $type = $planned->find($rule->type);

            return $type === null || RuleFit::findings($rule, $type->definition->fields, $type->beginnings)->isEmpty();
        });
    }
}
