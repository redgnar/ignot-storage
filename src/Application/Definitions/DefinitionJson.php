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

    /** Whether it says itself which lookups a type has, be it none. */
    public function decidesLookups(): bool
    {
        $document = json_decode($this->text);

        return $document instanceof \stdClass && property_exists($document, 'lookups');
    }

    public function decidingLookups(): self
    {
        $document = json_decode($this->text, flags: \JSON_THROW_ON_ERROR);
        \assert($document instanceof \stdClass);
        $document->lookups ??= [];

        return new self(json_encode($document, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));
    }
}
