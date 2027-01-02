<?php

declare(strict_types=1);

namespace App\Infrastructure\Definitions;

use App\Application\Definitions\Apply\DifferenceText;
use App\Application\Definitions\Apply\DifferenceTexts;
use App\Application\Definitions\Apply\ProfileToSave;
use App\Application\Definitions\Apply\StepsToDo;
use App\Application\Definitions\Apply\StepToDo;
use App\Application\Definitions\Apply\StorePlan;
use App\Application\Definitions\Apply\TypeToChange;
use App\Application\Definitions\Apply\TypeToDefine;
use App\Application\Definitions\DefinitionFinding;
use App\Application\Definitions\DefinitionFindings;
use App\Application\Definitions\DefinitionJson;
use App\Application\Definitions\DefinitionPath;
use App\Application\Definitions\Exception\StoreRefused;
use App\Application\Definitions\ProfileNames;
use App\Application\Definitions\SentFiles;
use App\Domain\Access\ProfileName;
use App\Domain\Objects\ExpectedRevision;
use App\Domain\Types\Exception\NameNotValid;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\ExpectedVersion;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeNames;
use Ingot\Error\MappingError;
use Ingot\JsonPointer;

/** Reads a plan, and puts the files it was made for into its steps. */
final readonly class AnsweredPlan
{
    /**
     * @throws NameNotValid
     * @throws StoreRefused
     * @throws ValueNotValid
     */
    public static function read(RemoteAnswer $answer, SentFiles $files): StorePlan
    {
        $lookups = $answer->object('lookups');
        $only = $answer->object('only_in_the_store');

        return new StorePlan(
            new StepsToDo(...array_map(static fn(RemoteAnswer $step): StepToDo => self::step($step, $files), $answer->lists('steps'))),
            self::types($lookups->texts('kept')),
            self::types($lookups->texts('lost')),
            self::types($only->texts('types')),
            self::profiles($only->texts('profiles')),
            new DefinitionFindings(...array_map(self::finding(...), $answer->lists('findings'))),
        );
    }

    private static function step(RemoteAnswer $step, SentFiles $files): StepToDo
    {
        $do = $step->text('do');
        $name = match ($do) {
            'define', 'change' => new TypeName($step->text('type')),
            'save' => new ProfileName($step->text('profile')),
            default => throw $step->another(),
        };
        $body = $step->has('definition')
            ? new DefinitionJson($step->json('definition'))
            : $files->of(DefinitionPath::of($name))->definition ?? throw $step->another();

        return match (true) {
            $name instanceof ProfileName => new ProfileToSave($name, new ExpectedRevision($step->number('revision')), $body),
            $do === 'define' => new TypeToDefine($name, $body),
            default => new TypeToChange(
                $name,
                ExpectedVersion::parse($step->text('version')),
                new DifferenceTexts(...array_map(static fn(string $one): DifferenceText => new DifferenceText($one), $step->texts('differences'))),
                self::profiles($step->texts('profiles')),
                $body,
            ),
        };
    }

    private static function finding(RemoteAnswer $finding): DefinitionFinding
    {
        return new DefinitionFinding(
            DefinitionPath::parse($finding->text('file')),
            new MappingError(JsonPointer::fromString($finding->text('pointer')), $finding->text('code'), $finding->text('message'), null),
        );
    }

    /** @param list<string> $names */
    private static function types(array $names): TypeNames
    {
        return new TypeNames(...array_map(static fn(string $name): TypeName => new TypeName($name), $names));
    }

    /** @param list<string> $names */
    private static function profiles(array $names): ProfileNames
    {
        return new ProfileNames(...array_map(static fn(string $name): ProfileName => new ProfileName($name), $names));
    }
}
