<?php

declare(strict_types=1);

namespace ContractRegister\Form;

use ContractRegister\Store\Finding;

/** What the type cannot say, because it depends on the kind of counterparty. */
final readonly class CounterpartyRules
{
    /** @return list<Finding> */
    public static function findings(FormValues $values): array
    {
        $company = $values->text('kind') === 'company';
        $person = $values->text('kind') === 'person';
        $findings = [];

        foreach ([
            ['first_name', $person, 'A person has a first name.'],
            ['tax_number', $company, 'A company has a tax number.'],
        ] as [$field, $needed, $message]) {
            if ($needed && $values->text($field) === '') {
                $findings[] = new Finding('/' . $field, $message);
            }
        }

        foreach ([
            ['first_name', $company, 'Only a person has a first name.'],
            ['born_on', $company, 'Only a person has a birth date.'],
            ['tax_number', $person, 'Only a company has a tax number.'],
        ] as [$field, $unfitting, $message]) {
            if ($unfitting && $values->text($field) !== '') {
                $findings[] = new Finding('/' . $field, $message);
            }
        }

        // The type cannot require it: a field that a deletion clears cannot be required.
        foreach ($values->part('relations') as $number => $relation) {
            if (\is_array($relation) && !isset($relation['other']) && !isset($relation['find'])) {
                $findings[] = new Finding(\sprintf('/relations/%s/other', $number), 'Say who it is, or empty the row.');
            }
        }

        return $findings;
    }
}
