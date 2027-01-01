<?php

declare(strict_types=1);

namespace ContractRegister\Form;

use ContractRegister\Register\ContractShape;
use ContractRegister\Store\Filter;
use ContractRegister\Store\Finding;
use ContractRegister\Store\ObjectType;
use ContractRegister\Store\ShownTypes;
use ContractRegister\Store\StoreReader;
use ContractRegister\Store\StoreRefused;

/** What the type cannot say: fields that depend on others, and a number that no other contract has. */
final readonly class ContractRules
{
    public function __construct(private StoreReader $store, private ShownTypes $shown) {}

    /** @return list<Finding> */
    public function findings(string $id, FormValues $values): array
    {
        $status = $values->text('status');
        $number = $values->text('number');
        $end = ContractShape::of($this->shown->of(ObjectType::Contract))->field('ends_on');
        $endsOn = $values->text($end);
        $termination = $values->part('termination') !== [];
        $value = $values->text('yearly_value');

        return array_values(array_filter([
            $number === '' && \in_array($status, ['active', 'terminated', 'ended'], true) ? new Finding('/number', 'Only a draft can do without a number.') : null,
            $number !== '' && $this->isTaken($number, $id) ? new Finding('/number', 'Another contract has this number.') : null,
            $endsOn !== '' && $endsOn < $values->text('starts_on') ? new Finding('/' . $end, 'It would end before it starts.') : null,
            $value !== '' && !\is_float($values->document()['yearly_value'] ?? null) ? new Finding('/yearly_value', 'It is a number, such as 1200.50.') : null,
            $status === 'terminated' && !$termination ? new Finding('/termination/reason', 'Say why and when it was terminated.') : null,
            $termination && \in_array($status, ['draft', 'active'], true) ? new Finding('/termination/reason', 'Only a contract that is terminated or ended has a termination.') : null,
        ]));
    }

    /** Nothing keeps a number from being given between this question and the write, whether that saves or restores. */
    private function isTaken(string $number, string $id): bool
    {
        try {
            $contracts = $this->store->page(ObjectType::Contract, 'number', new Filter()->equal('number', $number), limit: 2)->objects;
        } catch (StoreRefused $refusal) {
            // No contract can have it, and the write will say why.
            return $refusal->isAboutTheFilter() ? false : throw $refusal;
        }

        foreach ($contracts as $contract) {
            if ($contract->id !== $id) {
                return true;
            }
        }

        return false;
    }
}
