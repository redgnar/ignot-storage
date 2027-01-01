<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\ObjectId;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\Value\ReferenceValue;
use Ingot\Error\MappingFailed;
use Ingot\Source;
use Ingot\Tree\JsonNode;

/**
 * A position in a list as a text for the client to send back. It names the order it belongs to, and for the order of a
 * field the major version of the type too, because a migration can give the field other values.
 */
final class PageCursor
{
    public static function write(ObjectSort $sort, ObjectView $last, MajorVersion $major): string
    {
        $value = $sort->field === null ? null : $sort->field->valueIn($last->content);

        return rtrim(strtr(base64_encode(json_encode([$sort->toString(), $value?->toJson(), $last->id->value, ...$sort->field === null ? [] : [$major->value]], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES)), '+/', '-_'), '=');
    }

    /** @throws ValueNotValid */
    public static function read(string $cursor, ObjectSort $sort, MajorVersion $major): PagePosition
    {
        try {
            $parts = JsonNode::of(Source::json((string) base64_decode(strtr($cursor, '-_', '+/'), true)));
            $written = $parts->get('/1');
            $value = $sort->field === null || $written->isNull() ? null : $sort->field->field->read($written);

            $ofThisOrder = $parts->get('/0')->string() === $sort->toString() && ($sort->field === null || $parts->get('/3')->int() === $major->value);

            // An address of a reference is not how a cursor is written, and taking it would confirm the name of a type.
            if ($ofThisOrder && !($value instanceof ReferenceValue && $written->string() !== $value->toJson())) {
                return new PagePosition(
                    $value,
                    new ObjectId($parts->get('/2')->string()),
                );
            }
        } catch (MappingFailed|ValueNotValid) {
        }

        throw new ValueNotValid('This is not a cursor of a list in this order, or the type was migrated since. Start with the first page.');
    }
}
