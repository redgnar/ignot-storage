<?php

declare(strict_types=1);

namespace App\Domain\Objects\Document;

use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Objects\Exception\WritesNotValid;
use App\Domain\Objects\ExpectedRevision;
use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectContentParser;
use App\Domain\Objects\ObjectWrite;
use App\Domain\Objects\ObjectWrites;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;
use Ingot\Error\MappingFailed;
use Ingot\JsonPointer;
use Ingot\MapperBuilder;
use Ingot\Source;
use Ingot\Tree\JsonNode;
use Ingot\TreeMapper;

/** Reads several writes, each finding at its own pointer. What is in a content is not looked at. */
final readonly class WritesDocuments
{
    /** Structures, lists and their entries count, and so do the members around the contents. */
    public const int MAX_VALUES = 100_000;

    private TreeMapper $mapper;

    public function __construct()
    {
        $this->mapper = MapperBuilder::create()->withSchemaResolver(AccessDocuments::schemaOf(...))->build();
    }

    /** @throws WritesNotValid */
    public function parse(string $json): ObjectWrites
    {
        $values = ObjectContentParser::countValues($json);

        if ($values > self::MAX_VALUES) {
            throw new WritesNotValid(ErrorReport::of(new MappingError(JsonPointer::root(), 'object.too_many_values', \sprintf('The writes have at most %d values together.', self::MAX_VALUES))));
        }

        $sent = json_decode($json);
        $contents = $this->takeContents($sent);

        try {
            $document = $this->mapper->map(WritesDocument::class, $sent instanceof \stdClass ? Source::array($sent) : Source::json($json));
        } catch (MappingFailed $refusal) {
            throw self::refused(...$refusal->report()->errors);
        }

        $findings = $writes = $named = [];

        foreach ($document->writes as $index => $one) {
            $at = JsonPointer::fromSegments(['writes', $index]);
            $object = $one->put ?? $one->delete;

            if ($object === null || ($one->put !== null && $one->delete !== null)) {
                $findings[] = new MappingError($at, 'writes.not_one_write', 'A write is an object with one member: "put" or "delete".');

                continue;
            }

            $at = $at->append($one->put === null ? 'delete' : 'put');

            if (isset($named[$object->type->value][$object->id->value])) {
                $findings[] = new MappingError($at->append('id'), 'writes.repeated_object', 'Each object is written once.', $object->id->value);
            }

            $named[$object->type->value][$object->id->value] = true;
            $expected = $object->expectedRevision === null ? null : new ExpectedRevision($object->expectedRevision);

            if ($one->put === null) {
                $writes[] = ObjectWrite::delete($object->type, $object->id, $expected);
            } elseif (isset($contents[$index])) {
                // Only together can they have that many.
                if ($values > ObjectContent::MAX_VALUES && ObjectContentParser::countValues((string) json_encode($contents[$index]->raw())) > ObjectContent::MAX_VALUES) {
                    $findings[] = new MappingError($at->append('content'), 'object.too_many_values', \sprintf('A document has at most %d values.', ObjectContent::MAX_VALUES));
                }

                $writes[] = ObjectWrite::put($object->type, $object->id, $contents[$index], $expected);
            } else {
                $findings[] = new MappingError($at->append('content'), 'writes.no_content', 'The content is an object with the values by the name of the field.');
            }
        }

        return $findings === [] ? new ObjectWrites(...$writes) : throw self::refused(...$findings);
    }

    /** @return array<int, JsonNode> by the place of the write; they are not in the document afterwards */
    private function takeContents(mixed $sent): array
    {
        $contents = [];

        foreach ($sent instanceof \stdClass && \is_array($sent->writes ?? null) ? array_values($sent->writes) : [] as $index => $write) {
            $put = $write instanceof \stdClass ? $write->put ?? null : null;

            if (!$put instanceof \stdClass) {
                continue;
            }

            if (($put->content ?? null) instanceof \stdClass) {
                $contents[$index] = JsonNode::of(Source::array($put->content));
            }

            unset($put->content);
        }

        return $contents;
    }

    private static function refused(MappingError ...$findings): WritesNotValid
    {
        return new WritesNotValid(ErrorReport::of(...\array_slice($findings, 0, ObjectContentParser::MAX_FINDINGS)));
    }
}
