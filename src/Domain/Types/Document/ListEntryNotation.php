<?php

declare(strict_types=1);

namespace App\Domain\Types\Document;

/** An entry of a list is described without what it shares with the list, and is a field like any other inside. */
final class ListEntryNotation
{
    /** The column of a list of simple values. */
    private const string NAME = 'value';

    /** Members a field has, and an entry has not. */
    public const array LEFT_OUT = ['name', 'classification', 'description', 'required', 'deprecated'];

    /** @param \stdClass $definition whose shape was checked */
    public static function complete(\stdClass $definition): void
    {
        foreach (\is_array($definition->fields ?? null) ? $definition->fields : [] as $field) {
            if ($field instanceof \stdClass && ($field->of ?? null) instanceof \stdClass) {
                $field->of->name = self::NAME;
                $field->of->classification = $field->classification ?? null;
                $field->of->description = $field->description ?? null;
            }
        }
    }

    /** @param \stdClass $definition as complete() left it */
    public static function shorten(\stdClass $definition): void
    {
        foreach (\is_array($definition->fields ?? null) ? $definition->fields : [] as $field) {
            if ($field instanceof \stdClass && ($field->of ?? null) instanceof \stdClass) {
                foreach (self::LEFT_OUT as $member) {
                    unset($field->of->{$member});
                }
            }
        }
    }
}
