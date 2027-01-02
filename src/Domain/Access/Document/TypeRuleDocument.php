<?php

declare(strict_types=1);

namespace App\Domain\Access\Document;

use App\Domain\Access\CheckedVersions;
use App\Domain\Access\ClassificationRule;
use App\Domain\Access\ClassificationRules;
use App\Domain\Access\FieldRule;
use App\Domain\Access\FieldRules;
use App\Domain\Access\Permissions;
use App\Domain\Access\RowFilter;
use App\Domain\Access\TypeRule;
use App\Domain\Access\WriteAction;
use App\Domain\Types\Field\Classification;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\TypeName;

final readonly class TypeRuleDocument
{
    /**
     * The mapper does not follow the imports, hence the whole name of a class.
     *
     * @param array<array-key, \App\Domain\Access\Visibility> $classifications
     * @param array<array-key, \App\Domain\Access\Visibility> $fields by the path of the field
     */
    public function __construct(
        public ?RowFilter $filter = null,
        public array $classifications = [],
        public array $fields = [],
        public ?PermissionsDocument $may = null,
    ) {}

    /** @return array<string, RowFilter> by the places of their members, such as "filter" and "may/create/filter" */
    public function filters(): array
    {
        $filters = ['filter' => $this->filter];

        foreach (WriteAction::cases() as $action) {
            $filters['may/' . $action->value . '/filter'] = $this->may?->for($action)?->filter;
        }

        return array_filter($filters, static fn(?RowFilter $filter): bool => $filter !== null);
    }

    public function of(string $type, CheckedVersions $checked): TypeRule
    {
        $classifications = $fields = [];

        foreach ($this->classifications as $classification => $visibility) {
            $classifications[] = new ClassificationRule(new Classification((string) $classification), $visibility);
        }

        foreach ($this->fields as $path => $visibility) {
            $fields[] = new FieldRule(new FieldPath((string) $path), $visibility);
        }

        $name = new TypeName($type);

        return new TypeRule($name, $this->filter, new ClassificationRules(...$classifications), new FieldRules(...$fields), $checked->of($name), $this->may?->permissions() ?? new Permissions());
    }
}
