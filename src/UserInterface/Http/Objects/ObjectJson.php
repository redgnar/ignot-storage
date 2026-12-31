<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use App\Application\Objects\RevisionView;
use App\Application\Objects\Selection\SelectedField;
use App\Application\Objects\Selection\SelectedFields;
use App\Application\Objects\ShownObject;
use App\Domain\Objects\Authorship;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\StructureField;
use App\Domain\Types\Value\FieldValue;
use App\Domain\Types\Value\FieldValues;
use App\Domain\Types\Value\FileValue;
use App\Domain\Types\Value\ListValue;
use App\Domain\Types\Value\StructureValue;
use Ingot\JsonPointer;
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
    public static function of(ShownObject $object): array
    {
        return [
            'id' => $object->view->id->value,
            'revision' => $object->view->revision->value,
            'created' => self::authorship($object->view->created),
            'changed' => self::authorship($object->view->changed),
            'content' => self::shown($object),
        ];
    }

    /** @return array<string, mixed> */
    public static function ofRevision(RevisionView $view): array
    {
        return ['id' => $view->id->value]
            + self::revision($view->revision->number, $view->revision->authorship, $view->revision->restoredFrom)
            + ['content' => $view->revision->content === null ? null : self::content($view->revision->content->values, $view->shown)];
    }

    /** @return array{revision: int, changed: array{at: string, by: string}, restored_from: int|null} */
    public static function revision(RevisionNumber $number, Authorship $authorship, ?RevisionNumber $restoredFrom): array
    {
        return ['revision' => $number->value, 'changed' => self::authorship($authorship), 'restored_from' => $restoredFrom?->value];
    }

    /** @return array<string, mixed> */
    private static function shown(ShownObject $object): array
    {
        $values = self::content($object->view->content->values, $object->selection->fields, $object);

        foreach ($object->dependents() as $type => $dependents) {
            $values[$type] = [
                'objects' => array_map(static fn(ShownObject|ObjectId $one): string|array => $one instanceof ObjectId ? $one->value : self::connected($one), array_values($dependents->objects)),
                'next' => $dependents->next,
            ];
        }

        return $values;
    }

    /** @return array<string, mixed> */
    private static function connected(ShownObject $object): array
    {
        return ['id' => $object->view->id->value] + self::shown($object);
    }

    /**
     * @param ShownObject|null $holder null when nothing is opened
     *
     * @return array<string, mixed>
     */
    private static function content(FieldValues $content, SelectedFields $shown, ?ShownObject $holder = null, ?JsonPointer $within = null): array
    {
        $values = [];

        foreach ($shown as $selected) {
            $name = $selected->field->name;
            $values[$name->value] = self::value($content->of($name), $selected, $holder, ($within ?? JsonPointer::root())->append($name->value));
        }

        return $values;
    }

    private static function value(?FieldValue $value, SelectedField $selected, ?ShownObject $holder, JsonPointer $at): mixed
    {
        $field = $selected->field;

        if ($field instanceof ListField) {
            $entries = [];

            foreach ($value instanceof ListValue ? $value->entries : [] as $position => $entry) {
                $entries[] = self::entry($entry, $selected, $holder, $at->append($position));
            }

            return $entries;
        }

        if ($field instanceof StructureField && $value instanceof StructureValue) {
            return self::content($value->values, $selected->inside ?? SelectedFields::all($field->fields), $holder, $at);
        }

        return self::simple($value, $selected, $holder, $at);
    }

    private static function entry(FieldValue $entry, SelectedField $selected, ?ShownObject $holder, JsonPointer $at): mixed
    {
        if ($entry instanceof StructureValue && $selected->inside !== null) {
            // The empty fields of a thousand entries would make it too large to be sent back.
            return (object) array_filter(self::content($entry->values, $selected->inside, $holder, $at), static fn(mixed $value): bool => $value !== null);
        }

        return self::simple($entry, $selected, $holder, $at);
    }

    private static function simple(?FieldValue $value, SelectedField $selected, ?ShownObject $holder, JsonPointer $at): mixed
    {
        $opened = $selected->opened === null ? null : $holder?->openedAt($at);

        if ($opened !== null) {
            return self::connected($opened);
        }

        if (!$value instanceof FileValue) {
            return $value?->toJson();
        }

        $facts = $holder?->factsAt($at, $value->id);

        return $facts === null ? $value->toJson() : ['id' => $value->toJson()] + $facts;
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
