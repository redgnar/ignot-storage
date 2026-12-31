<?php

declare(strict_types=1);

namespace App\Application\Access;

use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\Filter\FilterParser;
use App\Application\Objects\LocatedField;
use App\Domain\Access\Profile;
use App\Domain\Access\ProfileRepository;
use App\Domain\Access\TypeRule;
use App\Domain\Access\WidenedFields;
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

    /** @param FieldSuccession $became what the fields of the former definition become */
    public function __invoke(TypeDefinition $former, TypeDefinition $new, FieldSuccession $became): AffectedProfiles
    {
        $affected = [];

        foreach ($this->profiles->withRuleFor($new->name) as $profile) {
            $rule = $profile->types->of($new->name) ?? throw new \LogicException('It has a rule for the type.');
            $one = self::affected($profile, $rule, $former->fields, $new->fields, $became);

            if (!$one->findings->isEmpty() || \count($one->shown) > 0) {
                $affected[] = $one;
            }
        }

        return new AffectedProfiles(...$affected);
    }

    private static function affected(Profile $profile, TypeRule $rule, Fields $former, Fields $new, FieldSuccession $became): AffectedProfile
    {
        $findings = self::findings($rule, $former, $new);

        return new AffectedProfile($profile->name, $findings, $findings->isEmpty() ? $rule->widenedBy($former, $became, $new) : new WidenedFields());
    }

    private static function findings(TypeRule $rule, Fields $former, Fields $new): ErrorReport
    {
        $at = JsonPointer::fromSegments(['types', $rule->type->value]);
        $findings = [];

        foreach ($rule->fields as $field) {
            if (LocatedField::find($new, $field->field->value) === null) {
                $findings[] = CheckProfile::unknownField($at->append('fields')->append($field->field->value), $field->field->value);
            }
        }

        try {
            iterator_to_array($rule->filter === null ? new \EmptyIterator() : FilterParser::parameters($rule->filter->expression, $new));
        } catch (QueryNotValid $refusal) {
            foreach ($refusal->findings as $finding) {
                $findings[] = new MappingError($at->append('filter'), $finding->code, $finding->message, $rule->filter->expression);
            }
        }

        if ($findings === [] && $rule->shown($new) === null && $rule->shown($former) !== null) {
            $findings[] = new MappingError($at, 'profile.shows_nothing', 'The profile shows no field of the type any more.', $rule->type->value);
        }

        return ErrorReport::of(...$findings);
    }
}
