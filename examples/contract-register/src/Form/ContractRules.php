<?php

declare(strict_types=1);

namespace ContractRegister\Form;

use ContractRegister\Register\ContractShape;
use ContractRegister\Store\Finding;
use ContractRegister\Store\ObjectType;
use ContractRegister\Store\ShownTypes;

/** What the type cannot say: fields that depend on others. */
final readonly class ContractRules
{
    public function __construct(private ShownTypes $shown) {}

    /** @return list<Finding> */
    public function findings(FormValues $values): array
    {
        $status = $values->text('status');
        $end = ContractShape::of($this->shown->of(ObjectType::Contract))->field('ends_on');
        $endsOn = $values->text($end);
        $termination = $values->part('termination') !== [];
        $value = $values->text('yearly_value');

        return array_values(array_filter([
            $values->text('number') === '' && \in_array($status, ['active', 'terminated', 'ended'], true) ? new Finding('/number', 'Only a draft can do without a number.') : null,
            $endsOn !== '' && $endsOn < $values->text('starts_on') ? new Finding('/' . $end, 'It would end before it starts.') : null,
            $value !== '' && !\is_float($values->document()['yearly_value'] ?? null) ? new Finding('/yearly_value', 'It is a number, such as 1200.50.') : null,
            $status === 'terminated' && !$termination ? new Finding('/termination/reason', 'Say why and when it was terminated.') : null,
            $termination && \in_array($status, ['draft', 'active'], true) ? new Finding('/termination/reason', 'Only a contract that is terminated or ended has a termination.') : null,
        ]));
    }
}
