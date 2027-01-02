<?php

declare(strict_types=1);

namespace App\Application\Access;

use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\GetType;
use App\Domain\Access\ProfileRepository;
use App\Domain\Types\Change\FieldSuccession;
use App\Domain\Types\TypeName;
use Ingot\Error\ErrorReport;

/** Says which profiles see something of a type that has just been defined. To be asked afterwards, so that none that is saved meanwhile is missed. */
final readonly class FindOpeningProfiles
{
    public function __construct(private ProfileRepository $profiles, private GetType $getType) {}

    /** @throws TypeNotFound */
    public function __invoke(TypeName $name): AffectedProfiles
    {
        $type = ($this->getType)($name);
        $opening = [];

        foreach ($this->profiles->withRuleFor($name) as $profile) {
            $rule = $profile->types->of($name);

            if ($rule === null || !RuleFit::findings($rule, $type->definition->fields, $type->beginnings)->isEmpty()) {
                continue;
            }

            $shown = $rule->widenedBy(null, new FieldSuccession(), $type->definition->fields);

            if (\count($shown) > 0) {
                $opening[] = new AffectedProfile($profile->name, ErrorReport::of(), $shown);
            }
        }

        return new AffectedProfiles(...$opening);
    }
}
