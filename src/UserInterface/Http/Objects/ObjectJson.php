<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use App\Application\Objects\ObjectView;
use App\Domain\Objects\Authorship;
use App\Domain\Types\Field\Fields;
use Symfony\Component\HttpFoundation\JsonResponse;

/** An object in an answer. Its "content" can be sent back as it is. */
final class ObjectJson
{
    /**
     * Escaped characters would make the content too long to be sent back.
     *
     * @param array<string, mixed> $body
     */
    public static function response(array $body): JsonResponse
    {
        return new JsonResponse(json_encode($body, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_LINE_TERMINATORS | \JSON_UNESCAPED_SLASHES), json: true);
    }

    /** @return array<string, mixed> */
    public static function of(ObjectView $object, Fields $shown): array
    {
        $content = [];

        foreach ($shown as $field) {
            $content[$field->name->value] = $object->content->valueOf($field->name)?->toJson();
        }

        return [
            'id' => $object->id->value,
            'revision' => $object->revision->value,
            'created' => self::authorship($object->created),
            'changed' => self::authorship($object->changed),
            'content' => $content,
        ];
    }

    /** @return array{at: string, by: string} */
    private static function authorship(Authorship $authorship): array
    {
        return ['at' => $authorship->at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'), 'by' => $authorship->by->value];
    }
}
