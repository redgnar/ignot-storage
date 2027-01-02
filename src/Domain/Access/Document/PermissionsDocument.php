<?php

declare(strict_types=1);

namespace App\Domain\Access\Document;

use App\Domain\Access\Permission;
use App\Domain\Access\Permissions;
use App\Domain\Access\WriteAction;

final readonly class PermissionsDocument
{
    public function __construct(
        public ?PermissionDocument $create = null,
        public ?PermissionDocument $change = null,
        public ?PermissionDocument $delete = null,
    ) {}

    /** @return self|null null for none, so that nothing is written of them */
    public static function of(Permissions $permissions): ?self
    {
        $document = static function (WriteAction $action) use ($permissions): ?PermissionDocument {
            $permission = $permissions->of($action);

            return $permission === null ? null : new PermissionDocument($permission->filter);
        };

        return $permissions->areNone() ? null : new self($document(WriteAction::Create), $document(WriteAction::Change), $document(WriteAction::Delete));
    }

    public function for(WriteAction $action): ?PermissionDocument
    {
        return match ($action) {
            WriteAction::Create => $this->create,
            WriteAction::Change => $this->change,
            WriteAction::Delete => $this->delete,
        };
    }

    public function permissions(): Permissions
    {
        $permission = static fn(?PermissionDocument $document): ?Permission => $document === null ? null : new Permission($document->filter);

        return new Permissions($permission($this->create), $permission($this->change), $permission($this->delete));
    }

    /** @return array<string, string> what each action is limited to, and an empty text when it is not */
    public function described(): array
    {
        $said = [];

        foreach (WriteAction::cases() as $action) {
            $permission = $this->for($action);

            if ($permission !== null) {
                $said[$action->value] = $permission->filter->expression ?? '';
            }
        }

        return $said;
    }
}
