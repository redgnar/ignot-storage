<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Domain\Access\ProfileName;
use App\Domain\Types\TypeName;

/** Where a file of the directory is. */
final readonly class DefinitionPath
{
    public const string ENDING = '.json';

    public string $value;

    /** @param string $name as the file has it, which need not be one a type or a profile can have */
    public function __construct(public DefinitionKind $kind, public string $name)
    {
        $this->value = $kind->value . '/' . $name . self::ENDING;
    }

    public static function of(TypeName|ProfileName $name): self
    {
        return new self($name instanceof TypeName ? DefinitionKind::Type : DefinitionKind::Profile, $name->value);
    }
}
