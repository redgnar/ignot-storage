<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Domain\Types\Exception\DefinitionNotValid;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeDefinitionParser;

/** Keeps the last ones by their text, so that a changed definition is never taken for the former. */
final class ParsedDefinitions
{
    public const int MAX_KEPT = 64;

    /** Parsed, a text takes up to some 25 times its length in the memory of a worker. */
    public const int MAX_LENGTH = 1_048_576;

    /** @var array<string, TypeDefinition> */
    private array $kept = [];
    private int $length = 0;

    public function __construct(private readonly TypeDefinitionParser $parser) {}

    /** @throws DefinitionNotValid */
    public function of(string $json): TypeDefinition
    {
        if (isset($this->kept[$json])) {
            return $this->kept[$json];
        }

        $definition = $this->parser->parse($json);
        $this->kept[$json] = $definition;
        $this->length += \strlen($json);

        foreach ($this->kept as $oldest => $_) {
            if (\count($this->kept) <= self::MAX_KEPT && $this->length <= self::MAX_LENGTH) {
                break;
            }

            unset($this->kept[$oldest]);
            $this->length -= \strlen($oldest);
        }

        return $definition;
    }
}
