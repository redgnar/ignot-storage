<?php

declare(strict_types=1);

namespace App\Tests\Application\Diagnostics;

use App\Application\Diagnostics\StoreCommand;
use PHPUnit\Framework\TestCase;

final class DocumentedCommandsTest extends TestCase
{
    public function testTheTableHasEveryCommandAndWhenItIsMissed(): void
    {
        // GIVEN
        $document = file_get_contents(\dirname(__DIR__, 3) . '/docs/architecture.md');
        self::assertIsString($document);

        // WHEN
        preg_match_all('/^\| `(app:[a-z:-]+)` \| [^|]+ \| ([^|]+) \|/m', $document, $rows);

        // THEN
        self::assertEqualsCanonicalizing(
            array_map(static fn(StoreCommand $command): string => $command->value . ' ' . $command->longestPause(), StoreCommand::cases()),
            array_map(static fn(string $command, string $pause): string => $command . ' ' . $pause, $rows[1], $rows[2]),
        );
    }
}
