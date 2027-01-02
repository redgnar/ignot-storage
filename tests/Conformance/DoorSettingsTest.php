<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;

final class DoorSettingsTest extends ConformanceTestCase
{
    /** @param array<string, string> $settings */
    #[TestWith([['DOOR' => 'both'], 'DOOR'])]
    #[TestWith([['DOOR' => 'management', 'TRUSTED_CALLERS' => ''], 'TRUSTED_CALLERS'])]
    #[TestWith([['DOOR' => 'management', 'TRUSTED_CALLERS' => 'key', 'APPLICATION_KEYS' => ''], 'APPLICATION_KEYS'])]
    #[TestWith([['DOOR' => 'public', 'ALLOWED_ORIGINS' => '*'], 'ALLOWED_ORIGINS'])]
    public function testTheServiceDoesNotStartWithASettingItCannotUse(array $settings, string $named): void
    {
        // GIVEN
        $server = new Process(['rr', 'serve', '-o', 'http.address=127.0.0.1:8098', '-o', 'http.pool.num_workers=1'], \dirname(__DIR__, 2), $settings, timeout: 30);

        // WHEN
        $status = $server->run();

        // THEN
        self::assertNotSame(0, $status);
        self::assertStringContainsString($named, $server->getOutput() . $server->getErrorOutput());
    }
}
