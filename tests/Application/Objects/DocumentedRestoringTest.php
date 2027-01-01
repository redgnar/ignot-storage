<?php

declare(strict_types=1);

namespace App\Tests\Application\Objects;

use App\Application\Objects\LeftReason;
use PHPUnit\Framework\TestCase;

final class DocumentedRestoringTest extends TestCase
{
    public function testEveryReasonIsDocumented(): void
    {
        // WHEN
        preg_match_all('/^\| `(restore\.[a-z_]+)` \|/m', (string) file_get_contents(\dirname(__DIR__, 3) . '/docs/writing-objects.md'), $rows);

        // THEN
        self::assertSame(array_column(LeftReason::cases(), 'value'), $rows[1]);
    }
}
