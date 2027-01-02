<?php

declare(strict_types=1);

namespace App\Domain\Types;

use App\Domain\Types\Document\DefinitionDocument;
use App\Domain\Types\Document\DefinitionShape;
use App\Domain\Types\Document\ListEntryNotation;
use App\Domain\Types\Exception\DefinitionNotValid;
use Ingot\Error\ErrorReport;
use Ingot\MapperBuilder;
use Ingot\Source;
use Ingot\TreeMapper;

final class TypeDefinitionParser
{
    /** Every finding costs time and memory, and a short document can hold very many of them. */
    public const int MAX_BYTES = 512 * 1024;

    private readonly TreeMapper $mapper;

    private readonly DefinitionShape $shape;

    public function __construct()
    {
        $this->mapper = MapperBuilder::create()->build();
        $this->shape = new DefinitionShape();
    }

    /** @throws DefinitionNotValid */
    public function parse(string $json): TypeDefinition
    {
        $source = Source::json($json);
        self::refuse($this->shape->check($source));
        $definition = $source->data();

        if ($definition instanceof \stdClass) {
            ListEntryNotation::complete($definition);
            $source = Source::array($definition);
        }

        self::refuse(DefinitionRules::check($this->read(DefinitionDocument::class, $source)));

        return $this->read(TypeDefinition::class, $source);
    }

    /**
     * @param string $json an object with nothing but the "lookups", as a definition has them
     *
     * @throws DefinitionNotValid when it is none, or the type cannot have them
     */
    public function parseLookups(TypeDefinition $of, string $json): Lookups
    {
        $source = Source::json($json);
        self::refuse($this->shape->checkLookups($source));
        $sent = $source->data();
        $definition = json_decode($this->write($of), flags: \JSON_THROW_ON_ERROR);
        \assert($sent instanceof \stdClass);
        \assert($definition instanceof \stdClass);
        $definition->lookups = $sent->lookups;

        return $this->parse(json_encode($definition, \JSON_THROW_ON_ERROR))->lookups;
    }

    /** The shortest document that parse() reads back as the same definition. */
    public function write(TypeDefinition $definition): string
    {
        $flags = \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES;
        $document = json_decode(json_encode($this->mapper->normalize($definition), $flags), flags: $flags);
        \assert($document instanceof \stdClass);
        ListEntryNotation::shorten($document);

        return json_encode($document, $flags);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function read(string $class, Source $source): object
    {
        $result = $this->mapper->tryMap($class, $source);
        self::refuse($result->errors());

        return $result->value();
    }

    private static function refuse(ErrorReport $findings): void
    {
        if (!$findings->isEmpty()) {
            throw new DefinitionNotValid($findings);
        }
    }
}
