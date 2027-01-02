<?php

declare(strict_types=1);

namespace App\Domain\Access\Document;

use App\Domain\Access\CheckedVersions;
use App\Domain\Access\ClassificationRule;
use App\Domain\Access\FieldRule;
use App\Domain\Access\ParameterName;
use App\Domain\Access\ParameterNames;
use App\Domain\Access\Profile;
use App\Domain\Access\ProfileName;
use App\Domain\Access\TypeRules;
use App\Domain\Access\Visibility;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\Description;
use Ingot\Attribute\Constraints;

/** A profile as it was sent: its shape is right, and its rules are not checked yet. */
final readonly class ProfileDocument
{
    /**
     * The mapper does not follow the imports, hence the whole name of a class.
     *
     * @param array<array-key, TypeRuleDocument> $types by the name of the type
     * @param list<\App\Domain\Access\ParameterName> $parameters
     */
    public function __construct(
        public Description $description,
        #[Constraints(minProperties: 1)]
        public array $types,
        public array $parameters = [],
    ) {}

    public static function of(Profile $profile): self
    {
        $types = [];

        foreach ($profile->types as $rule) {
            $types[$rule->type->value] = new TypeRuleDocument(
                $rule->filter,
                array_column(array_map(static fn(ClassificationRule $one): array => [$one->classification->value, $one->visibility], iterator_to_array($rule->classifications)), 1, 0),
                array_column(array_map(static fn(FieldRule $one): array => [$one->field->value, $one->visibility], iterator_to_array($rule->fields)), 1, 0),
                PermissionsDocument::of($rule->may),
            );
        }

        return new self($profile->description, $types, [...$profile->parameters]);
    }

    /** Whatever the order of its members is. */
    public function saysTheSameAs(self $other): bool
    {
        return $this->sorted() === $other->sorted();
    }

    /** Refuses the first thing wrong. */
    public function named(ProfileName $name, CheckedVersions $checked = new CheckedVersions(), RevisionNumber $revision = new RevisionNumber(1)): Profile
    {
        $rules = [];

        foreach ($this->types as $type => $rule) {
            $rules[] = $rule->of((string) $type, $checked);
        }

        return new Profile($name, $this->description, new ParameterNames(...$this->parameters), new TypeRules(...$rules), $revision);
    }

    /** @return array{string, list<string>, array<array-key, array{string|null, array<array-key, Visibility>, array<array-key, Visibility>, array<string, string>}>} */
    private function sorted(): array
    {
        $parameters = array_map(static fn(ParameterName $one): string => $one->value, $this->parameters);
        sort($parameters);
        $types = array_map(static function (TypeRuleDocument $rule): array {
            [$classifications, $fields] = [$rule->classifications, $rule->fields];
            ksort($classifications);
            ksort($fields);

            return [$rule->filter?->expression, $classifications, $fields, $rule->may?->described() ?? []];
        }, $this->types);
        ksort($types);

        return [$this->description->value, $parameters, $types];
    }
}
