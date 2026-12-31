<?php

declare(strict_types=1);

namespace App\Application\Migrations;

use App\Application\Types\ReferencedTypes;
use App\Domain\Migrations\Document\MigrationDocuments;
use App\Domain\Migrations\Exception\MigrationNotValid;
use App\Domain\Migrations\FormulaReader;
use App\Domain\Migrations\MigrationPlan;
use App\Domain\Migrations\MigrationRequest;
use App\Domain\Types\Exception\DefinitionNotValid;
use App\Domain\Types\Type;
use Ingot\Error\ErrorReport;

final readonly class PlanMigration
{
    public function __construct(private FormulaReader $formulas, private ReferencedTypes $referencedTypes) {}

    /** @throws MigrationNotValid with what is wrong with the steps, and with the definition beside other types */
    public function __invoke(Type $type, MigrationRequest $request): MigrationPlan
    {
        $plan = null;
        $findings = ErrorReport::none();

        try {
            $plan = MigrationPlan::of($type->definition, $request, $this->formulas);
        } catch (MigrationNotValid $refusal) {
            $findings = $refusal->findings;
        }

        foreach ([$this->referencedTypes->check(...), $this->referencedTypes->checkDependents(...)] as $check) {
            try {
                $check($request->definition);
            } catch (DefinitionNotValid $refusal) {
                $findings = $findings->merge(MigrationDocuments::within('definition', $refusal->findings));
            }
        }

        return $plan !== null && $findings->isEmpty() ? $plan : throw new MigrationNotValid($findings);
    }
}
