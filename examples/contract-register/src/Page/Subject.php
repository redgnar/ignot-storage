<?php

declare(strict_types=1);

namespace ContractRegister\Page;

use ContractRegister\Form\Names;
use ContractRegister\Store\StoredObject;
use ContractRegister\Store\StoreReader;

/** An object as somebody decides about it, also one that was deleted. */
final readonly class Subject
{
    /**
     * @param int $revision the newest one
     * @param StoredObject|null $current null when it is deleted
     */
    private function __construct(
        public Section $section,
        public string $id,
        public int $revision,
        public ?StoredObject $current,
        public string $name,
        public bool $erased,
    ) {}

    public static function read(StoreReader $store, Section $section, string $id): self
    {
        $type = $section->type();
        [$newest, $before] = [...$store->history($type, $id, limit: 2)->entries, null, null];
        \assert($newest !== null);
        $current = $newest->hasContent ? $store->one($type, $id, '*') : null;
        // A deletion follows a revision with the content, unless that was erased.
        $content = $current === null && $before?->hasContent === true ? $store->revision($type, $id, $before->revision)->content : $current?->content;

        return new self($section, $id, $current->revision ?? $newest->revision, $current, $content === null ? 'An erased ' . $type->value : Names::name($type, $content), $content === null);
    }
}
