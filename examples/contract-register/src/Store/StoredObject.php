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
        public Change $changed,
    ) {}

    public static function read(mixed $answer): self
    {
        $answer = Answer::read($answer);

        return new self($answer->text('id'), $answer->number('revision'), $answer->content() ?? throw new \UnexpectedValueException('The store answered with an object without content.'), $answer->change('changed'));
    }

    public function text(string $field): string
    {
        $value = $this->content[$field] ?? null;

        return \is_string($value) ? $value : '';
    }
}
