<?php

declare(strict_types=1);

namespace App\Application\Access;

use App\Domain\Access\Profile;
use App\Domain\Access\ProfileRepository;
use App\Domain\Access\TypeRule;
use App\Domain\Access\WidenedFields;
use App\Domain\Access\WriteAction;
use App\Domain\Types\Change\FieldBeginnings;
use App\Domain\Types\Change\FieldSuccession;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\TypeDefinition;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;
use Ingot\JsonPointer;

/** Says which profiles would open nothing of a type any more, or begin to show something, if it had another definition. */
final readonly class FindAffectedProfiles
{
    public function __construct(private ProfileRepository $profiles) {}

    /**
     * @param FieldSuccession $became what the fields of the former definition become
     * @param FieldBeginnings $before of the fields of the former one
     * @param FieldBeginnings $beginnings of the fields of the new one
     *
     * @return AffectedProfiles none that opened nothing of the type before either
     */
    public function __invoke(TypeDefinition $former, TypeDefinition $new, FieldSuccession $became, FieldBeginnings $before, FieldBeginnings $beginnings): AffectedProfiles
    {
        $affected = [];

        foreach ($this->profiles->withRuleFor($new->name) as $profile) {
            $rule = $profile->types->of($new->name) ?? throw new \LogicException('It has a rule for the type.');

            if (!RuleFit::findings($rule, $former->fields, $before)->isEmpty()) {
                continue;
            }

            $one = self::affected($profile, $rule, $former->fields, $new->fields, $became, $before, $beginnings);

            if ($one->isAffected()) {
                $affected[] = $one;
            }
        }

        return new AffectedProfiles(...$affected);
    }

    private static function affected(Profile $profile, TypeRule $rule, Fields $former, Fields $new, FieldSuccession $became, FieldBeginnings $before, FieldBeginnings $beginnings): AffectedProfile
    {
        $findings = self::findings($rule, $former, $new, $beginnings);

        if (!$findings->isEmpty()) {
            return new AffectedProfile($profile->name, $findings, new WidenedFields(), ErrorReport::of());
        }

        $unwritable = [];

        foreach (WriteAction::cases() as $action) {
            if (WriteFit::findings($rule, $former, $before, $action)->isEmpty()) {
                array_push($unwritable, ...WriteFit::findings($rule, $new, $beginnings, $action)->errors);
            }
        }

        return new AffectedProfile($profile->name, $findings, $rule->widenedBy($former, $became, $new), ErrorReport::of(...$unwritable));
    }

    private static function findings(TypeRule $rule, Fields $former, Fields $new, FieldBeginnings $beginnings): ErrorReport
    {
        $findings = RuleFit::findings($rule, $new, $beginnings);

        return $findings->isEmpty() && $rule->shown($new) === null && $rule->shown($former) !== null
            ? ErrorReport::of(new MappingError(JsonPointer::fromSegments(['types', $rule->type->value]), 'profile.shows_nothing', 'The profile shows no field of the type any more.', $rule->type->value))
            : $findings;
    }
}
