<?php

declare(strict_types=1);

namespace App\Tests\Storage;

/** Gives some bytes and then ends the way a killed upload does. */
final class BrokenStream
{
    /** @var resource|null */
    public $context;

    private bool $begun = false;

    public function stream_open(): bool
    {
        return true;
    }

    public function stream_read(int $count): string
    {
        if ($this->begun) {
            throw new BrokenOff('The upload broke off.');
        }

        $this->begun = true;

        return str_repeat('x', min(3, $count));
    }

    public function stream_eof(): bool
    {
        return false;
    }

    /** @return array<string, int> */
    public function stream_stat(): array
    {
        return ['size' => 1000];
    }
}
