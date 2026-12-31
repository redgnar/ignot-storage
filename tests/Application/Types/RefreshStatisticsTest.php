<?php

declare(strict_types=1);

namespace App\Tests\Application\Types;

use App\Application\Types\ActiveTypes;
use App\Application\Types\GetType;
use App\Application\Types\Port\TypeStatistics;
use App\Application\Types\RefreshStatistics;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinitionParser;
use App\Tests\Application\Types\Fake\InMemoryCatalogue;
use App\Tests\Application\Types\Fake\InMemoryTypes;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class RefreshStatisticsTest extends TestCase
{
    public function testEveryTypeIsRefreshedAndSaysHowLongItTook(): void
    {
        // GIVEN
        $types = new InMemoryTypes();

        foreach (['contract', 'unit'] as $name) {
            $type = Type::define($types->nextId(), new TypeDefinitionParser()->parse(\sprintf('{"name": "%s", "description": "One.", "fields": [{"name": "a", "kind": "text", "classification": "public", "description": "A."}]}', $name)), new \DateTimeImmutable('2026-12-31'));
            $type->activate();
            $types->save($type);
        }

        $clock = new MockClock('2026-12-31 02:00:00');
        $statistics = new class ($clock) implements TypeStatistics {
            public function __construct(private readonly MockClock $clock) {}

            public function renew(Type $type): void
            {
                $this->clock->sleep($type->definition->name->value === 'unit' ? 0.5 : 61);
            }
        };

        // WHEN
        $refreshed = [];

        foreach (new RefreshStatistics(new ActiveTypes(new InMemoryCatalogue(['contract', 'unit']), new GetType($types)), $statistics, $clock)() as $type) {
            $refreshed[$type->name->value] = $type->seconds;
        }

        // THEN
        self::assertSame(['contract' => 61.0, 'unit' => 0.5], $refreshed);
    }
}
