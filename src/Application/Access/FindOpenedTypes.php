<?php

declare(strict_types=1);

namespace App\Application\Access;

use App\Application\Types\ActiveTypes;
use App\Application\Types\Exception\TypeNotFound;
use App\Domain\Access\ProfileName;
use App\Domain\Access\ProfileRepository;
use App\Domain\Types\TypeNames;

/** Says what a profile with a rule for every type opens now. To be asked after it is saved, so that no type that is defined meanwhile is missed. */
final readonly class FindOpenedTypes
{
    public function __construct(private ProfileRepository $profiles, private ActiveTypes $types) {}

    /**
     * @return TypeNames|null those of which something is seen, null when the profile names each of its types
     *
     * @throws TypeNotFound
     */
    public function __invoke(ProfileName $name): ?TypeNames
    {
        $rules = $this->profiles->find($name)?->types;

        if ($rules?->others === null) {
            return null;
        }

        $opened = [];

        foreach ($this->types as $type) {
            $fields = $type->definition->fields;
            $rule = $rules->of($type->definition->name);

            if ($rule?->shown($fields) !== null && RuleFit::findings($rule, $fields, $type->beginnings)->isEmpty()) {
                $opened[] = $type->definition->name;
            }
        }

        return new TypeNames(...$opened);
    }
}
