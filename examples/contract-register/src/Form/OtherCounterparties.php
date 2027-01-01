<?php

declare(strict_types=1);

namespace ContractRegister\Form;

use ContractRegister\Store\Filter;
use ContractRegister\Store\Finding;
use ContractRegister\Store\ObjectType;
use ContractRegister\Store\StoreReader;
use ContractRegister\Store\StoreRefused;

/** There are too many counterparties for a list to choose from, so a row of relations is asked for by a part of a name. */
final readonly class OtherCounterparties
{
    private const int SHOWN = 10;

    /**
     * @param list<Finding> $findings one for each row that was asked for, which cannot be saved yet
     * @param array<int, array<string, string>> $found names by the ids, by the number of the row
     */
    private function __construct(
        public FormValues $values,
        public array $findings,
        public array $found,
    ) {}

    public static function askedFor(FormValues $values, StoreReader $store): self
    {
        $relations = $values->part('relations');
        $findings = $found = [];

        foreach ($relations as $number => $relation) {
            if (!\is_int($number) || !\is_array($relation) || !\is_string($relation['find'] ?? null)) {
                continue;
            }

            $part = $relation['find'];
            $place = \sprintf('/relations/%d/other', $number);

            try {
                $page = $store->page(ObjectType::Counterparty, 'name,first_name,tax_number,born_on', new Filter()->contains('name', $part), 'name', limit: self::SHOWN);
            } catch (StoreRefused $refusal) {
                $findings[] = $refusal->isAboutTheFilter() ? new Finding($place, 'This cannot be searched for. Type only a part of the name.') : throw $refusal;

                continue;
            }

            $findings[] = new Finding($place, match (true) {
                $page->objects === [] => \sprintf('No last name and no name of a company has “%s” in it.', $part),
                $page->next !== null => \sprintf('These are the first %d with “%s” in the last name or the name of the company. Choose one, or type more of it.', self::SHOWN, $part),
                default => \sprintf('These have “%s” in the last name or the name of the company. Choose one.', $part),
            });

            foreach ($page->objects as $one) {
                $found[$number][$one->id] = \sprintf('%s, %s', Names::name(ObjectType::Counterparty, $one->content), $one->text('tax_number') . $one->text('born_on'));
            }

            if ($page->objects !== []) {
                unset($relation['find']);
                $relations[$number] = $relation;
            }
        }

        return new self($values->with('relations', $relations), $findings, $found);
    }
}
