<?php

declare(strict_types=1);

namespace App\Application\Access\Issuer;

use App\Application\Access\Issuer\Port\SignedTokens;
use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\Filter\FilterParser;
use App\Domain\Access\Issuer\Document\IssuerDocument;
use App\Domain\Access\Issuer\IssuerName;
use App\Domain\Access\Issuer\IssuerRepository;
use App\Domain\Access\Profile;
use App\Domain\Access\ProfileRepository;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\TypeRepository;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;
use Ingot\JsonPointer;

/** Holds an issuer to what is in the store, and its keys to what can be checked with them. */
final readonly class CheckIssuer
{
    public function __construct(private IssuerRepository $issuers, private ProfileRepository $profiles, private TypeRepository $types, private SignedTokens $tokens) {}

    public function __invoke(IssuerName $name, IssuerDocument $issuer): ErrorReport
    {
        $holder = $this->issuers->calledSo($issuer->issuer);
        $findings = $holder === null || $holder->value === $name->value ? [] : [new MappingError(JsonPointer::fromSegments(['issuer']), 'issuer.taken', \sprintf('The issuer "%s" has it already.', $holder->value), $issuer->issuer->value)];

        foreach ($issuer->keys as $index => $key) {
            if (!$this->tokens->canCheckWith($key)) {
                $findings[] = new MappingError(JsonPointer::fromSegments(['keys', $index, 'public_key']), 'issuer.key_not_valid', \sprintf('It is not a public key for %s. ES256 takes a key of the curve P-256, and RS256 one for RSA with at least 2048 bits and a usual exponent, such as 65537.', $key->algorithm->value));
            }
        }

        return ErrorReport::of(...$findings, ...$this->profiles($issuer));
    }

    /** @return \Generator<int, MappingError> */
    private function profiles(IssuerDocument $issuer): \Generator
    {
        $known = $profiles = [];

        foreach ($issuer->profiles as $index => $name) {
            $profile = $this->profiles->find($name);

            if ($profile === null) {
                yield new MappingError(JsonPointer::fromSegments(['profiles', $index]), 'issuer.unknown_profile', \sprintf('There is no profile "%s".', $name->value), $name->value);

                continue;
            }

            $profiles[] = $profile;

            foreach ($profile->parameters as $parameter) {
                $known[$parameter->value] = true;

                if (!isset($issuer->values[$parameter->value])) {
                    yield new MappingError(JsonPointer::fromSegments(['values', $parameter->value]), 'issuer.missing_value', \sprintf('The profile "%s" needs a value for it.', $name->value));
                }
            }
        }

        // A profile that is not there may be the one that has it.
        foreach (\count($profiles) === \count($issuer->profiles) ? array_diff_key($issuer->values, $known) : [] as $name => $source) {
            yield new MappingError(JsonPointer::fromSegments(['values', $name]), 'issuer.unknown_value', 'None of the profiles has such a parameter.');
        }

        foreach ($profiles as $profile) {
            yield from $this->fixedValues($issuer, $profile);
        }
    }

    /** @return \Generator<int, MappingError> */
    private function fixedValues(IssuerDocument $issuer, Profile $profile): \Generator
    {
        foreach ($profile->types as $rule) {
            $fields = $rule->filter === null ? null : $this->types->find($rule->type)?->definition->fields;

            try {
                $uses = $rule->filter === null || $fields === null ? [] : iterator_to_array(FilterParser::parameters($rule->filter->expression, $fields), false);
            } catch (QueryNotValid) {
                continue;
            }

            foreach ($uses as $use) {
                $name = $use->parameter->value;
                $fixed = ($issuer->values[$name] ?? null)?->fixed;

                try {
                    if ($fixed !== null) {
                        $use->field->read($fixed);
                    }
                } catch (ValueNotValid $refusal) {
                    yield new MappingError(JsonPointer::fromSegments(['values', $name, 'fixed']), 'issuer.value_not_valid', \sprintf('It is compared with the field "%s" of the type "%s". %s', $use->field->path(), $rule->type->value, $refusal->getMessage()), $fixed);
                }
            }
        }
    }
}
