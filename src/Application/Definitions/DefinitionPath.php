<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Domain\Access\ProfileName;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\TypeName;

/** Where a file of the directory is. */
final readonly class DefinitionPath
{
    public const string ENDING = '.json';

    public string $value;

    /** @param string $name as the file has it, which need not be one a type or a profile can have. That of a migration begins with its type and a slash */
    public function __construct(public DefinitionKind $kind, public string $name)
    {
        $this->value = $kind->value . '/' . $name . self::ENDING;
    }

    /** @throws ValueNotValid */
    public static function parse(string $path): self
    {
        $kind = DefinitionKind::tryFrom(explode('/', $path)[0]);

        return $kind !== null && str_ends_with($path, self::ENDING)
            ? new self($kind, substr($path, \strlen($kind->value) + 1, -\strlen(self::ENDING)))
            : throw new ValueNotValid(\sprintf('"%s" is not the path of a type, a profile or a migration.', $path));
    }

    /** @param string $file without its ending */
    public static function migration(string $type, string $file): self
    {
        return new self(DefinitionKind::Migration, $type . '/' . $file);
    }

    /** What it is called within its directory. */
    public function file(): string
    {
        return basename($this->name);
    }

    public static function of(TypeName|ProfileName $name): self
    {
        return new self($name instanceof TypeName ? DefinitionKind::Type : DefinitionKind::Profile, $name->value);
    }
}
