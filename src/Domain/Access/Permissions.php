<?php

declare(strict_types=1);

namespace App\Domain\Access;

/** What a profile may do with the objects of a type. What it does not say, it may not. */
final readonly class Permissions
{
    public function __construct(private ?Permission $create = null, private ?Permission $change = null, private ?Permission $delete = null) {}

    public function of(WriteAction $action): ?Permission
    {
        return match ($action) {
            WriteAction::Create => $this->create,
            WriteAction::Change => $this->change,
            WriteAction::Delete => $this->delete,
        };
    }

    public function areNone(): bool
    {
        return array_all(WriteAction::cases(), fn(WriteAction $action): bool => $this->of($action) === null);
    }
}
