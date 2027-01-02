<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Definitions;

use App\Application\Access\AffectedProfile;
use App\Application\Definitions\ChangeTypeStep;
use App\Application\Definitions\DefineTypeStep;
use App\Application\Definitions\DefinitionFinding;
use App\Application\Definitions\DefinitionsPlan;
use App\Application\Definitions\PlanStep;
use App\Application\Definitions\SaveProfileStep;
use App\Domain\Access\ProfileName;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;

final readonly class PlanJson
{
    public function __construct(private TypeDefinitionParser $definitions) {}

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
                'differences' => \count($step->differences) === 0 ? ['its tables are not what the definition says'] : array_map(DifferenceWords::of(...), iterator_to_array($step->differences, false)),
                'profiles' => array_map(static fn(AffectedProfile $one): string => $one->name->value, iterator_to_array($step->profiles, false)),
            ] + $this->toSend($step->definition, $step->isTheFile),
            $step instanceof SaveProfileStep => ['do' => 'save', 'profile' => $step->name->value, 'revision' => $step->revision->value],
            default => throw new \LogicException(\sprintf('No JSON for "%s".', $step::class)),
        };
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
