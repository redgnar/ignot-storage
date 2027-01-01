<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\ObjectContent;
use App\Domain\Types\Change\FieldSuccession;
use App\Domain\Types\Change\PlacedFields;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Field\Fields;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;
use Ingot\JsonPointer;

/** Finds the values of an older content that would come under the name of another field. */
final readonly class OtherFields
{
    /** @param FieldSuccession $became what the fields of the content have become until now */
    private function __construct(private FieldSuccession $became, private PlacedFields $present) {}

    /**
     * @param FieldSuccession $became what the fields of the content have become until now
     * @param Fields $present the fields the type has now
     *
     * @return ErrorReport each at its place in the content. What is not in the type any more is not among them
     */
    public static function in(ObjectContent $content, FieldSuccession $became, Fields $present): ErrorReport
    {
        /** @var array<string, mixed> $members */
        $members = json_decode($content->toJson(), true, flags: \JSON_THROW_ON_ERROR);

        return ErrorReport::of(...new self($became, PlacedFields::of($present))->among($members, '', JsonPointer::root()));
    }

    /**
     * @param array<array-key, mixed> $members
     * @param string $within the beginning of their paths
     *
     * @return \Generator<int, MappingError>
     */
    private function among(array $members, string $within, JsonPointer $at): \Generator
    {
        foreach ($members as $name => $value) {
            $path = new FieldPath($within . $name);

            if ($this->became->of($path)?->value !== $path->value) {
                if ($this->present->at($path) !== null) {
                    yield new MappingError($at->append($name), 'object.other_field', 'A migration has put another field under this name.', $path->value);
                }

                continue;
            }

            // Of a list each entry, of a structure itself.
            foreach (\is_array($value) && array_is_list($value) ? $value : ['' => $value] as $index => $entry) {
                if (\is_array($entry)) {
                    yield from $this->among($entry, $path->value . '.', $index === '' ? $at->append($name) : $at->append($name)->append($index));
                }
            }
        }
    }
}
