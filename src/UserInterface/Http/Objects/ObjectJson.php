<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use App\Application\Objects\ObjectView;
use App\Application\Objects\RevisionView;
use App\Domain\Objects\Authorship;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\StructureField;
use App\Domain\Types\Value\FieldValues;
use App\Domain\Types\Value\StructureValue;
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
        return [
            'id' => $object->id->value,
            'revision' => $object->revision->value,
            'created' => self::authorship($object->created),
            'changed' => self::authorship($object->changed),
            'content' => self::content($object->content->values, $shown),
        ];
    }

    /** @return array<string, mixed> */
    public static function ofRevision(RevisionView $view): array
    {
        return ['id' => $view->id->value]
            + self::revision($view->revision->number, $view->revision->authorship, $view->revision->restoredFrom)
            + ['content' => $view->revision->content === null ? null : self::content($view->revision->content->values, $view->fields)];
    }

    /** @return array{revision: int, changed: array{at: string, by: string}, restored_from: int|null} */
    public static function revision(RevisionNumber $number, Authorship $authorship, ?RevisionNumber $restoredFrom): array
    {
        return ['revision' => $number->value, 'changed' => self::authorship($authorship), 'restored_from' => $restoredFrom?->value];
    }

    /** @return array<string, mixed> */
    private static function content(FieldValues $content, Fields $shown): array
    {
        $values = [];

        foreach ($shown as $field) {
            $value = $content->of($field->name);
            $values[$field->name->value] = match (true) {
                // The empty fields of a thousand entries would make it too large to be sent back.
                $field instanceof ListField => $value?->toJson() ?? [],
                $field instanceof StructureField && $value instanceof StructureValue => self::content($value->values, $field->fields),
                default => $value?->toJson(),
            };
        }

        return $values;
    }

    public static function moment(\DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    /** @return array{at: string, by: string} */
    public static function authorship(Authorship $authorship): array
    {
        return ['at' => self::moment($authorship->at), 'by' => $authorship->by->value];
    }
}
