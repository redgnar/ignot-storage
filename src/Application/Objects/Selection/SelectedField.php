<?php

declare(strict_types=1);

namespace App\Application\Objects\Selection;

use App\Domain\Types\Field\Field;

final readonly class SelectedField
{
    /**
     * @param SelectedFields|null $inside what to show of a structure or of each entry of a list, null for everything
     * @param Selection|null $opened what to show of the object a reference points at, null for its id
     */
    public function __construct(public Field $field, public ?SelectedFields $inside = null, public ?Selection $opened = null) {}
}
