<?php

declare(strict_types=1);

namespace ContractRegister\Form;

use ContractRegister\Store\StoredObject;

/** Somebody was faster. Their changes go into the form, except where something else was typed. */
final readonly class Conflict
{
    /** @param list<Difference> $differences */
    private function __construct(
        public StoredObject $current,
        public FormValues $before,
        public FormValues $theirs,
        public FormValues $values,
        public array $differences,
    ) {}

    /** @param array<string, mixed> $before the content the form was opened with */
    public static function between(array $before, StoredObject $current, FormValues $typed): self
    {
        $before = FormValues::stored($before);
        $theirs = FormValues::stored($current->content);
        $values = $typed;
        $differences = [];

        foreach (array_keys($before->fields + $theirs->fields) as $field) {
            [$was, $is, $mine] = array_map(static fn(FormValues $one): mixed => $one->document()[$field] ?? null, [$before, $theirs, $typed]);

            if ($is === $was || $is === $mine) {
                continue;
            }

            $differences[] = new Difference($field, $was, $is, $mine, $mine !== $was);

            if ($mine === $was) {
                $values = $values->with($field, $theirs->fields[$field] ?? null);
            }
        }

        return new self($current, $before, $theirs, $values, $differences);
    }
}
