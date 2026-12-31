<?php

declare(strict_types=1);

namespace App\Application\Access;

use App\Application\Objects\Filter\FilterParser;
use App\Application\Objects\LocatedField;
use App\Application\Types\GetType;
use App\Domain\Access\Document\AccessTokenRequestDocument;
use App\Domain\Access\FileScope;
use App\Domain\Access\Profile;
use App\Domain\Types\Exception\ValueNotValid;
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
    public function __invoke(AccessTokenRequestDocument $request, ?Profile $profile): ErrorReport
    {
        $findings = [];

        if ($request->validFor !== null && $request->only?->allows($request->validFor) === false) {
            $findings[] = new MappingError(JsonPointer::fromSegments(['valid_for']), 'token.too_long_for_a_file', \sprintf('A token for one file is valid for at most %d seconds.', FileScope::MAX_LIFETIME), $request->validFor->seconds);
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
            if ($rule->filter === null) {
                continue;
            }

            foreach (FilterParser::parameters($rule->filter->expression, ($this->getType)($rule->type)->definition->fields) as $use) {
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

    /** @return \Generator<int, MappingError> */
    private function file(?FileScope $only, Profile $profile): \Generator
    {
        if ($only === null) {
            return;
        }

        if ($profile->types->of($only->type) === null) {
            yield new MappingError(JsonPointer::fromSegments(['only', 'type']), 'token.unknown_type', \sprintf('The profile has no type "%s".', $only->type->value), $only->type->value);

            return;
        }

        $field = LocatedField::find(($this->getType)($only->type)->definition->fields, $only->file->value);

        // The entries of a list hold a file each.
        if (!$field instanceof LocatedField || !$field->field instanceof FileField || $field->part instanceof ListField) {
            yield new MappingError(JsonPointer::fromSegments(['only', 'file']), 'token.not_one_file', \sprintf('"%s" is not a field that holds one file.', $only->file->value), $only->file->value);
        }
    }
}
