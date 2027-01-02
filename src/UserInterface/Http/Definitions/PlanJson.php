<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Definitions;

use App\Application\Access\AffectedProfile;
use App\Application\Access\AffectedProfiles;
use App\Application\Definitions\ChangeTypeStep;
use App\Application\Definitions\DefineTypeStep;
use App\Application\Definitions\DefinitionFinding;
use App\Application\Definitions\DefinitionsPlan;
use App\Application\Definitions\MigrateTypeStep;
use App\Application\Definitions\PlanStep;
use App\Application\Definitions\SaveProfileStep;
use App\Application\Definitions\WaitForMigrationStep;
use App\Domain\Access\ProfileName;
use App\Domain\Migrations\Document\MigrationDocuments;
use App\Domain\Migrations\MigrationRequest;
use App\Domain\Migrations\MoveStep;
use App\Domain\Migrations\RenameStep;
use App\Domain\Migrations\Step;
use App\Domain\Types\Change\Differences;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;

final readonly class PlanJson
{
    public function __construct(private TypeDefinitionParser $definitions, private MigrationDocuments $migrations) {}

    public function write(DefinitionsPlan $plan): string
    {
        return json_encode([
            'steps' => array_map($this->step(...), iterator_to_array($plan->steps)),
            'lookups' => ['kept' => self::names($plan->keptLookups), 'lost' => self::names($plan->lostLookups)],
            'only_in_the_store' => ['types' => self::names($plan->onlyTypes), 'profiles' => self::names($plan->onlyProfiles)],
            'findings' => array_map(
                static fn(DefinitionFinding $one): array => ['file' => $one->file->value, 'pointer' => $one->error->pointer->toString(), 'code' => $one->error->code, 'message' => $one->error->message],
                iterator_to_array($plan->findings),
            ),
        ], \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
    }

    /** @return array<string, mixed> */
    private function step(PlanStep $step): array
    {
        return match (true) {
            $step instanceof DefineTypeStep => ['do' => 'define', 'type' => $step->definition->name->value] + $this->toSend($step->definition, $step->isTheFile),
            $step instanceof ChangeTypeStep => [
                'do' => 'change',
                'type' => $step->definition->name->value,
                'version' => $step->version->toString(),
                'differences' => \count($step->differences) === 0 ? ['its tables are not what the definition says'] : self::differences($step->differences),
                'profiles' => self::profiles($step->profiles),
            ] + ($step->with === null ? [] : ['with' => $step->with->file()]) + $this->toSend($step->definition, $step->isTheFile),
            $step instanceof MigrateTypeStep => [
                'do' => 'migrate',
                'type' => $step->request->definition->name->value,
                'version' => $step->version->toString(),
                'with' => $step->with?->file(),
                'differences' => [...self::renames($step->request), ...self::differences($step->differences)],
                'profiles' => self::profiles($step->profiles),
                'can_be_tried' => $step->canBeTried,
            ] + ($step->with !== null && $step->isTheFile ? [] : ['migration' => json_decode($this->migrations->write($step->request), flags: \JSON_THROW_ON_ERROR)]),
            $step instanceof WaitForMigrationStep => ['do' => 'wait', 'type' => $step->migration->type->value, 'version' => $step->migration->from->toString(), 'id' => $step->migration->id->value],
            $step instanceof SaveProfileStep => ['do' => 'save', 'profile' => $step->name->value, 'revision' => $step->revision->value],
            default => throw new \LogicException(\sprintf('No JSON for "%s".', $step::class)),
        };
    }

    /** @return list<string> */
    private static function renames(MigrationRequest $request): array
    {
        $renames = array_filter(iterator_to_array($request->steps, false), static fn(Step $step): bool => $step instanceof RenameStep || $step instanceof MoveStep);

        return array_values(array_map(static fn(RenameStep|MoveStep $step): string => \sprintf('the field "%s" becomes "%s"', $step->from->value, $step->to->value), $renames));
    }

    /** @return list<string> */
    private static function differences(Differences $differences): array
    {
        return array_map(DifferenceWords::of(...), iterator_to_array($differences, false));
    }

    /** @return list<string> */
    private static function profiles(AffectedProfiles $profiles): array
    {
        return array_map(static fn(AffectedProfile $one): string => $one->name->value, iterator_to_array($profiles, false));
    }

    /** @return array<string, mixed> nothing when the file is what is sent */
    private function toSend(TypeDefinition $definition, bool $isTheFile): array
    {
        return $isTheFile ? [] : ['definition' => json_decode($this->definitions->write($definition), flags: \JSON_THROW_ON_ERROR)];
    }

    /**
     * @param iterable<TypeName|ProfileName> $names
     *
     * @return list<string>
     */
    private static function names(iterable $names): array
    {
        $texts = [];

        foreach ($names as $name) {
            $texts[] = $name->value;
        }

        return $texts;
    }
}
