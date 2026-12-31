<?php

declare(strict_types=1);

namespace ContractRegister\Form;

use ContractRegister\Store\Filter;
use ContractRegister\Store\Finding;
use ContractRegister\Store\ObjectType;
use ContractRegister\Store\StoreReader;

/** What the type cannot say: fields that depend on others, and a number that no other contract has. */
final readonly class ContractRules
{
    public function __construct(private StoreReader $store) {}

    /** @return list<Finding> */
    public function findings(string $id, FormValues $values): array
    {
        $status = $values->text('status');
        $number = $values->text('number');
        $endsOn = $values->text('ends_on');
        $termination = $values->part('termination') !== [];
        $value = $values->text('yearly_value');

        return array_values(array_filter([
            $number === '' && \in_array($status, ['active', 'terminated', 'ended'], true) ? new Finding('/number', 'Only a draft can do without a number.') : null,
            $number !== '' && $this->isTaken($number, $id) ? new Finding('/number', 'Another contract has this number.') : null,
            $endsOn !== '' && $endsOn < $values->text('starts_on') ? new Finding('/ends_on', 'It would end before it starts.') : null,
            $value !== '' && !\is_float($values->document()['yearly_value'] ?? null) ? new Finding('/yearly_value', 'It is a number, such as 1200.50.') : null,
            $status === 'terminated' && !$termination ? new Finding('/termination/reason', 'Say why and when it was terminated.') : null,
            $termination && \in_array($status, ['draft', 'active'], true) ? new Finding('/termination/reason', 'Only a contract that is terminated or ended has a termination.') : null,
        ]));
    }

    /** Two that are saved at the same moment can still get the same number. */
    private function isTaken(string $number, string $id): bool
    {
        foreach ($this->store->page(ObjectType::Contract, 'number', new Filter()->equal('number', $number), limit: 2)->objects as $contract) {
            if ($contract->id !== $id) {
                return true;
            }
        }

        return false;
    }
}
