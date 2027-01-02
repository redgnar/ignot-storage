<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Definitions;

use App\Domain\Types\Change\Difference;
use App\Domain\Types\Change\DifferenceKind;

/** For somebody who reads what a change does before it is done. */
final readonly class DifferenceWords
{
    public static function of(Difference $difference): string
    {
        $field = $difference->field === null ? null : \sprintf('the field "%s"', $difference->field->value);
        $segments = $difference->at->segments;
        $member = \sprintf('"%s"%s', array_last($segments) ?? '', $field === null ? '' : ' of ' . $field);

        return match ($difference->kind) {
            DifferenceKind::Field => $field . ' is new',
            DifferenceKind::RequiredField => $field . ' is new and required',
            DifferenceKind::Removal => $field . ' goes',
            DifferenceKind::Required => $field . ' becomes required',
            DifferenceKind::Optional => $field . ' is not required any more',
            DifferenceKind::WiderLimit => $member . ' allows more',
            DifferenceKind::NarrowerLimit => $member . ' allows less',
            DifferenceKind::Filterable, DifferenceKind::Searchable, DifferenceKind::Option => $member . ' is switched',
            DifferenceKind::Order => 'the order of ' . $member . ' is another',
            DifferenceKind::Kind, DifferenceKind::Digits, DifferenceKind::Target, DifferenceKind::OnDelete, DifferenceKind::Description, DifferenceKind::Classification, DifferenceKind::Lookups, DifferenceKind::Unique => $member . ' is another',
        };
    }
}
