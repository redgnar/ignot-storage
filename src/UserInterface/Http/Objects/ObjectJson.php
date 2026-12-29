<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use App\Application\Objects\ObjectView;
use App\Domain\Objects\Authorship;
use App\Domain\Types\Field\Fields;

/** An object in an answer. Its "content" can be sent back as it is. */
final class ObjectJson
{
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
