<?php

declare(strict_types=1);

namespace ContractRegister\Tests;

use ContractRegister\Store\Filter;
use PHPUnit\Framework\TestCase;

final class FilterTest extends TestCase
{
    public function testConditionsAreJoinedAndEmptyValuesAreLeftOut(): void
    {
        // GIVEN
        $filter = new Filter()->equal('name', '')->beginsWith('name', '')->contains('name', '')->atMost('ends_on', '');

        // THEN
        self::assertSame('', $filter->toString());
        self::assertSame(
            "status == 'active' and name contains 'a\\'b' and ends_on <= '2027-01-01' and contract in ['a', 'b']",
            $filter->equal('status', 'active')->contains('name', "a'b")->atMost('ends_on', '2027-01-01')->in('contract', ['a', 'b'])->toString(),
        );
    }

    public function testAValueCannotBecomeACondition(): void
    {
        self::assertSame("name == '\\\\\\' or kind != \\''", new Filter()->equal('name', "\\' or kind != '")->toString());
    }
}
