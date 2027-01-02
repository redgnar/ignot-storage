<?php

declare(strict_types=1);

namespace App\Application\Access;

use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\Filter\FilterParser;
use App\Application\Objects\Filter\ParameterUse;
use App\Application\Objects\LocatedField;
use App\Application\Types\GetType;
use App\Domain\Access\Document\AccessTokenRequestDocument;
use App\Domain\Access\FileScope;
use App\Domain\Access\Profile;
use App\Domain\Access\TypeRule;
use App\Domain\Access\WriteAction;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\FileField;
use App\Domain\Types\Field\ListField;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;
use Ingot\JsonPointer;

/** Holds a request for a token to its profile. */
final readonly class CheckAccessTokenRequest
{
    public function __construct(private GetType $getType) {}

    /** @param Profile|null $profile the one it names, null when there is none */
    public function __invoke(AccessTokenRequestDocument $request, TrustedCaller $caller, ?Profile $profile): ErrorReport
    {
        $findings = [];

        if ($request->validFor !== null && $request->only?->allows($request->validFor) === false) {
            $findings[] = new MappingError(JsonPointer::fromSegments(['valid_for']), 'token.too_long_for_a_file', \sprintf('A token for one file is valid for at most %d seconds.', FileScope::MAX_LIFETIME), $request->validFor->seconds);
        }

        try {
            $caller->check($request->actor);
        } catch (ValueNotValid $refusal) {
            $findings[] = new MappingError(JsonPointer::fromSegments(['actor']), 'token.foreign_actor', $refusal->getMessage(), $request->actor->value);
        }
        if ($profile === null) {
            $findings[] = new MappingError(JsonPointer::fromSegments(['profile']), 'token.unknown_profile', \sprintf('There is no profile "%s".', $request->profile->value), $request->profile->value);

            return ErrorReport::of(...$findings);
        }

        return ErrorReport::of(...$findings, ...$this->values($request->values, $profile), ...$this->file($request->only, $profile));
    }

    /**
     * @param array<array-key, mixed> $values
     *
     * @return \Generator<int, MappingError>
     */
    private function values(array $values, Profile $profile): \Generator
    {
        $parameters = [];

        foreach ($profile->parameters as $parameter) {
            $parameters[] = $parameter->value;

            if (!\array_key_exists($parameter->value, $values)) {
                yield new MappingError(JsonPointer::fromSegments(['values', $parameter->value]), 'token.missing_value', 'The profile needs a value for it.');
            }
        }

        foreach (array_diff_key($values, array_flip($parameters)) as $name => $value) {
            yield new MappingError(JsonPointer::fromSegments(['values', $name]), 'token.unknown_value', 'The profile has no such parameter.', $value);
        }

        foreach ($profile->types as $rule) {
            $type = ($this->getType)($rule->type);
            $fields = $type->definition->fields;

            try {
                $uses = $rule->filter === null ? [] : iterator_to_array(FilterParser::parameters($rule->filter->expression, $fields), false);
            } catch (QueryNotValid) {
                $uses = null;
            }

            if ($uses === null || !RuleFit::findings($rule, $fields, $type->beginnings)->isEmpty()) {
                yield new MappingError(JsonPointer::fromSegments(['profile']), 'token.profile_does_not_fit', \sprintf('The profile does not fit the type "%s" any more. Send the profile again to learn what is wrong.', $rule->type->value), $profile->name->value);
            }

            foreach ([...$uses ?? [], ...self::ofWrites($rule, $fields)] as $use) {
                $name = $use->parameter->value;

                if (!\array_key_exists($name, $values)) {
                    continue;
                }

                try {
                    $use->field->read($values[$name]);
                } catch (ValueNotValid $refusal) {
                    yield new MappingError(
                        JsonPointer::fromSegments(['values', $name]),
                        'token.value_not_valid',
                        \sprintf('It is compared with the field "%s" of the type "%s". %s', $use->field->path(), $rule->type->value, $refusal->getMessage()),
                        $values[$name],
                    );
                }
            }
        }
    }

    /** @return \Generator<int, ParameterUse> none of a filter that does not fit the type any more: then nothing is written, and reading goes on */
    private static function ofWrites(TypeRule $rule, Fields $fields): \Generator
    {
        foreach (WriteAction::cases() as $action) {
            $filter = $rule->may->of($action)?->filter;

            try {
                yield from $filter === null ? [] : iterator_to_array(FilterParser::parameters($filter->expression, $fields), false);
            } catch (QueryNotValid) {
                continue;
            }
        }
    }

    /** @return \Generator<int, MappingError> */
    private function file(?FileScope $only, Profile $profile): \Generator
    {
        if ($only === null) {
            return;
        }

        $rule = $profile->types->of($only->type);

        if ($rule === null) {
            yield new MappingError(JsonPointer::fromSegments(['only', 'type']), 'token.unknown_type', \sprintf('The profile has no type "%s".', $only->type->value), $only->type->value);

            return;
        }

        $shown = $rule->shown(($this->getType)($only->type)->definition->fields);
        $field = $shown === null ? null : LocatedField::find($shown, $only->file->value);

        // The entries of a list hold a file each, and a hidden or masked field is refused in the same words as an unknown one.
        if (!$field instanceof LocatedField || !$field->field instanceof FileField || $field->part instanceof ListField) {
            yield new MappingError(JsonPointer::fromSegments(['only', 'file']), 'token.not_one_file', \sprintf('"%s" is not a field that holds one file.', $only->file->value), $only->file->value);
        }
    }
}
