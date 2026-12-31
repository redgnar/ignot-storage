<?php

declare(strict_types=1);

namespace ContractRegister\Tests;

use ContractRegister\Store\StoreRefused;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class StoreRefusedTest extends TestCase
{
    #[TestWith([400, '{"errors": [{"parameter": "filter"}]}', true])]
    #[TestWith([400, '{"errors": [{"parameter": "filter"}, {"parameter": "sort"}]}', false])]
    #[TestWith([400, '{"errors": [{"pointer": "/number"}]}', false])]
    #[TestWith([503, '{"errors": [{"parameter": "filter"}]}', false])]
    #[TestWith([500, '', false])]
    public function testOnlyARefusedFilterIsAboutTheFilter(int $status, string $answer, bool $expected): void
    {
        // THEN
        self::assertSame($expected, new StoreRefused('GET /objects/contract', $status, $answer)->isAboutTheFilter());
    }
}
