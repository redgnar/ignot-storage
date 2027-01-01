<?php

declare(strict_types=1);

namespace ContractRegister\Store;

/** How far one is. */
final readonly class Migration
{
    /** @param string|null $obstacle why it got no further the last time */
    public function __construct(
        public string $state,
        public int $objects,
        public int $copied,
        public int $failed,
        public ?string $obstacle,
    ) {}

    public static function read(Answer $answer): self
    {
        return new self($answer->text('state'), $answer->numberOrNull('objects') ?? 0, $answer->number('copied'), $answer->number('failed'), $answer->textOrNull('obstacle'));
    }

    public function isOver(): bool
    {
        return \in_array($this->state, ['switched', 'abandoned'], true);
    }
}
