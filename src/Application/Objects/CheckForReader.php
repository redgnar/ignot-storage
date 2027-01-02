<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Access\Exception\AccessTokenRefused;
use App\Application\Access\Exception\TypeNotReadable;
use App\Application\Access\Reader;
use App\Application\Access\VisibleType;
use App\Application\Access\VisibleTypes;
use App\Application\Objects\Port\ObjectRegistry;
use App\Application\Types\Exception\TypeNotFound;
use App\Domain\Files\ObjectFiles;
use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Objects\ObjectKeys;
use App\Domain\Objects\ObjectReference;
use App\Domain\Objects\ObjectReferences;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\TypeName;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;
use Ingot\JsonPointer;

/** What somebody with a token is told about the references and files of a content: of what they do not see, that it is not there. */
final readonly class CheckForReader
{
    public function __construct(private VisibleTypes $types, private ObjectRegistry $registry) {}

    /**
     * Belongs in the transaction of the write, after the references and files were looked for.
     *
     * @param Fields $fields every field of the type
     * @param ObjectContent|null $before what may stay, whether it is seen or not
     * @param ErrorReport $found what the store found wrong with them
     * @param ObjectKeys $written what is written with it, and judged by itself
     */
    public function __invoke(Reader $reader, VisibleType $type, Fields $fields, ObjectContent $content, ?ObjectContent $before, ErrorReport $found, ObjectKeys $written): ErrorReport
    {
        $refused = array_fill_keys(array_map(static fn(MappingError $one): string => $one->pointer->toString(), $found->errors), true);
        $references = iterator_to_array(ObjectReferences::in($fields, $content), false);
        $visible = $this->visible($reader, $references);
        $former = $before === null ? [] : array_fill_keys(array_map(self::place(...), iterator_to_array(ObjectReferences::in($fields, $before), false)), true);
        $findings = [];

        foreach ($references as $one) {
            if (isset($refused[$one->at->toString()]) || !($visible->has($one->to, $one->id) || $written->has($one->to, $one->id) || isset($former[self::place($one)]))) {
                $findings[] = new MappingError(self::shown($type, $one->at), 'object.no_such_target', $type->knows($one->to)
                    ? \sprintf('There is no object of the type "%s" with this id.', $one->to->value)
                    : 'There is no object with this id that the field can point at.');
            }
        }

        foreach (ObjectFiles::in($fields, $content) as $one) {
            if (isset($refused[$one->at->toString()])) {
                $findings[] = new MappingError(self::shown($type, $one->at), 'object.no_such_file', 'There is no such file for this field and this object, or its upload was not finished.');
            }
        }

        return ErrorReport::of(...$findings);
    }

    /** @param list<ObjectReference> $references */
    private function visible(Reader $reader, array $references): ObjectKeys
    {
        $ids = [];

        foreach ($references as $one) {
            $ids[$one->to->value][$one->id->value] = $one->id;
        }

        $visible = new ObjectKeys();

        foreach ($ids as $name => $some) {
            $visible = $visible->with(ObjectKeys::ofType(new TypeName($name), $this->ofType($reader, new TypeName($name), ...array_values($some))));
        }

        return $visible;
    }

    private function ofType(Reader $reader, TypeName $name, ObjectId ...$ids): ObjectIds
    {
        try {
            return $this->registry->visible($this->types->find($reader, $name), new ObjectIds(...$ids));
        } catch (TypeNotFound|TypeNotReadable|AccessTokenRefused) {
            return new ObjectIds();
        }
    }

    /** An entry of a list may move in it. */
    private static function place(ObjectReference $one): string
    {
        return implode(' ', [self::path($one->at), $one->to->value, $one->id->value]);
    }

    private static function path(JsonPointer $at): string
    {
        return implode('.', array_filter($at->segments, static fn(string $segment): bool => !ctype_digit($segment)));
    }

    private static function shown(VisibleType $type, JsonPointer $at): JsonPointer
    {
        return LocatedField::find($type->type->definition->fields, self::path($at)) instanceof LocatedField ? $at : JsonPointer::root();
    }
}
