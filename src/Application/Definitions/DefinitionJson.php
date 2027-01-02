<?php

declare(strict_types=1);

namespace App\Application\Definitions;

/** The body of a request that defines a type or saves a profile. */
final readonly class DefinitionJson
{
    public function __construct(public string $text) {}

    public function isJson(): bool
    {
        return json_validate($this->text);
    }

    /** The same without what only a reader needs. What a plan may have is counted in bytes. */
    public function compact(): string
    {
        return preg_replace('/("(?:[^"\\\\]++|\\\\.)*+")|\s++/', '$1', $this->text) ?? $this->text;
    }

    public function asDryRun(): self
    {
        $document = (object) json_decode($this->text, flags: \JSON_THROW_ON_ERROR);
        $document->dry_run = true;

        return new self(json_encode($document, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));
    }

    /** The same migration, done as the other one does it. */
    public function withStepsOf(self $other): self
    {
        $document = (object) json_decode($this->text, flags: \JSON_THROW_ON_ERROR);
        $document->steps = ((object) json_decode($other->text, flags: \JSON_THROW_ON_ERROR))->steps ?? [];

        return new self(json_encode($document, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));
    }

    /** Whether it says itself which lookups a type has, be it none. */
    public function decidesLookups(): bool
    {
        $document = json_decode($this->text);

        return $document instanceof \stdClass && property_exists($document, 'lookups');
    }

    /** Whether it is a migration, and not a definition alone. */
    public function isMigration(): bool
    {
        $document = json_decode($this->text);

        return $document instanceof \stdClass && (property_exists($document, 'definition') || property_exists($document, 'steps'));
    }

    public function migrationDecidesLookups(): bool
    {
        $definition = ((object) json_decode($this->text))->definition ?? null;

        return $definition instanceof \stdClass && property_exists($definition, 'lookups');
    }

    public function decidingLookups(): self
    {
        $document = json_decode($this->text, flags: \JSON_THROW_ON_ERROR);
        \assert($document instanceof \stdClass);
        $document->lookups ??= [];

        return new self(json_encode($document, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));
    }
}
