<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Domain\Access\ProfileName;
use App\Domain\Types\Exception\NameNotValid;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\TypeName;

/** What a page begins after. All types come before all profiles. */
final readonly class DefinitionsCursor
{
    public const string PATTERN = '^(types|profiles)\/[a-z][a-z0-9_]{0,23}$';

    public function __construct(public TypeName|ProfileName $after) {}

    /** @throws ValueNotValid */
    public static function parse(string $text): self
    {
        [$kind, $name] = explode('/', $text, 2) + ['', ''];

        try {
            return new self(match (DefinitionKind::tryFrom($kind)) {
                DefinitionKind::Type => new TypeName($name),
                DefinitionKind::Profile => new ProfileName($name),
                DefinitionKind::Migration, null => throw new ValueNotValid('A cursor is "types/" or "profiles/" and a name.'),
            });
        } catch (NameNotValid $refusal) {
            throw new ValueNotValid($refusal->getMessage(), previous: $refusal);
        }
    }

    public static function at(StoredType|StoredProfile $definition): self
    {
        return new self($definition->name);
    }

    public function toString(): string
    {
        return ($this->after instanceof TypeName ? DefinitionKind::Type : DefinitionKind::Profile)->value . '/' . $this->after->value;
    }
}
