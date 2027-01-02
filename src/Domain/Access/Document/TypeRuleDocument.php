<?php

declare(strict_types=1);

namespace App\Domain\Access\Document;

use App\Domain\Access\CheckedVersions;
use App\Domain\Access\ClassificationRule;
use App\Domain\Access\ClassificationRules;
use App\Domain\Access\FieldRule;
use App\Domain\Access\FieldRules;
use App\Domain\Access\RowFilter;
use App\Domain\Access\TypeRule;
use App\Domain\Types\Exception\ValueNotValid;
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
    ) {}

    public function of(string $type, CheckedVersions $checked): TypeRule
    {
        $fields = [];

        foreach ($this->fields as $path => $visibility) {
            $fields[] = new FieldRule(new FieldPath((string) $path), $visibility);
        }

        $name = new TypeName($type);

        return new TypeRule($name, $this->filter, $this->classifications(), new FieldRules(...$fields), $checked->of($name));
    }

    /** What it says of types that are not named. */
    public function everywhere(): ClassificationRules
    {
        return $this->filter === null && $this->fields === [] ? $this->classifications() : throw new ValueNotValid('A rule for every type has classifications only.');
    }

    private function classifications(): ClassificationRules
    {
        $classifications = [];

        foreach ($this->classifications as $classification => $visibility) {
            $classifications[] = new ClassificationRule(new Classification((string) $classification), $visibility);
        }

        return new ClassificationRules(...$classifications);
    }
}
