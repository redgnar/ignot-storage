<?php

declare(strict_types=1);

namespace App\Domain\Migrations;

use App\Domain\Types\Field\FieldPath;
use Ingot\Attribute\Name as Key;

/** The field keeps its values, as far as they fit what the new definition says about it. */
final readonly class CastStep implements Step
{
    public function __construct(
        public FieldPath $field,
        #[Key('on_error')]
        public OnError $onError = OnError::Reject,
    ) {}
}
