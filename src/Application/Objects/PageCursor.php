<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\ObjectId;
use App\Domain\Types\Exception\ValueNotValid;
use Ingot\Error\MappingFailed;
use Ingot\Source;
use Ingot\Tree\JsonNode;

/** A position in a list as a text for the client to send back. It names the order it belongs to. */
final class PageCursor
{
    public static function write(ObjectSort $sort, ObjectView $last): string
    {
        $value = $sort->field === null ? null : $sort->field->valueIn($last->content);

        return rtrim(strtr(base64_encode(json_encode([$sort->toString(), $value?->toJson(), $last->id->value], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES)), '+/', '-_'), '=');
    }

    /** @throws ValueNotValid */
    public static function read(string $cursor, ObjectSort $sort): PagePosition
    {
        try {
            $parts = JsonNode::of(Source::json((string) base64_decode(strtr($cursor, '-_', '+/'), true)));
            $value = $parts->get('/1');

            if ($parts->get('/0')->string() === $sort->toString()) {
                return new PagePosition(
                    $sort->field === null || $value->isNull() ? null : $sort->field->field->read($value),
                    new ObjectId($parts->get('/2')->string()),
                );
            }
        } catch (MappingFailed|ValueNotValid) {
        }

        throw new ValueNotValid('This is not a cursor of a list in this order.');
    }
}
