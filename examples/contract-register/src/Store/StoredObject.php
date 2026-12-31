<?php

declare(strict_types=1);

namespace ContractRegister\Store;

final readonly class StoredObject
{
    /** @param array<string, mixed> $content */
    public function __construct(
        public string $id,
        public int $revision,
        public array $content,
    ) {}

    public static function read(mixed $answer): self
    {
        if (!\is_array($answer) || !\is_string($answer['id'] ?? null) || !\is_int($answer['revision'] ?? null) || !\is_array($answer['content'] ?? null)) {
            throw new \UnexpectedValueException('The store answered with something that is no object.');
        }

        /** @var array<string, mixed> $content */
        $content = $answer['content'];

        return new self($answer['id'], $answer['revision'], $content);
    }

    public function text(string $field): string
    {
        $value = $this->content[$field] ?? null;

        return \is_string($value) ? $value : '';
    }
}
