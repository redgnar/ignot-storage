<?php

declare(strict_types=1);

namespace App\Application\Access;

use App\Application\Access\Exception\TokenForOneFile;
use App\Application\Types\TypeNames;
use App\Domain\Access\FileScope;
use App\Domain\Access\GivenValues;
use App\Domain\Access\ProfileName;
use App\Domain\Access\TypeRule;
use App\Domain\Access\TypeRules;
use App\Domain\Types\TypeName;

/** Who reads. VisibleTypes says what is there for them. */
final readonly class Reader
{
    /** @param FileScope|null $only null when more than one file is opened */
    public function __construct(public ProfileName $profile, private TypeRules $rules, public GivenValues $values = new GivenValues(), public ?FileScope $only = null) {}

    /**
     * @return TypeRule|null null when the type does not exist for them
     *
     * @throws TokenForOneFile
     */
    public function ruleOf(TypeName $type): ?TypeRule
    {
        return $this->only === null ? $this->rules->of($type) : throw new TokenForOneFile($this->profile);
    }

    /** As ruleOf(), for the bytes of a file. */
    public function ruleOfFiles(TypeName $type): ?TypeRule
    {
        return $this->rules->of($type);
    }

    /**
     * @return TypeNames|null null when every type exists for them
     *
     * @throws TokenForOneFile
     */
    public function types(): ?TypeNames
    {
        if ($this->only !== null) {
            throw new TokenForOneFile($this->profile);
        }

        return $this->rules->others === null
            ? new TypeNames(...array_map(static fn(TypeRule $rule): TypeName => $rule->type, iterator_to_array($this->rules, false)))
            : null;
    }
}
