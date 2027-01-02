<?php

declare(strict_types=1);

namespace App\Domain\Access\Document;

use App\Domain\Access\CheckedVersions;
use App\Domain\Access\ClassificationRule;
use App\Domain\Access\ClassificationRules;
use App\Domain\Access\FieldRule;
use App\Domain\Access\ParameterNames;
use App\Domain\Access\Profile;
use App\Domain\Access\ProfileName;
use App\Domain\Access\TypeRules;
use App\Domain\Access\Visibility;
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
        $types = $profile->types->others === null ? [] : [TypeRules::EVERY_TYPE => new TypeRuleDocument(classifications: self::classifications($profile->types->others))];

        foreach ($profile->types as $rule) {
            $types[$rule->type->value] = new TypeRuleDocument(
                $rule->filter,
                self::classifications($rule->classifications),
                array_column(array_map(static fn(FieldRule $one): array => [$one->field->value, $one->visibility], iterator_to_array($rule->fields)), 1, 0),
            );
        }

        return new self($profile->description, $types, [...$profile->parameters]);
    }

    /** @return array<string, Visibility> */
    private static function classifications(ClassificationRules $rules): array
    {
        return array_column(array_map(static fn(ClassificationRule $one): array => [$one->classification->value, $one->visibility], iterator_to_array($rules)), 1, 0);
    }

    /** Refuses the first thing wrong. */
    public function named(ProfileName $name, CheckedVersions $checked = new CheckedVersions()): Profile
    {
        $rules = [];
        $others = null;

        foreach ($this->types as $type => $rule) {
            if ($type === TypeRules::EVERY_TYPE) {
                $others = $rule->everywhere();
            } else {
                $rules[] = $rule->of((string) $type, $checked);
            }
        }

        return new Profile($name, $this->description, new ParameterNames(...$this->parameters), new TypeRules($others, ...$rules));
    }
}
