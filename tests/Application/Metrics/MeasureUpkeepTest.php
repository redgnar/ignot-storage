<?php

declare(strict_types=1);

namespace App\Tests\Application\Metrics;

use App\Application\Files\TypesWithFiles;
use App\Application\Metrics\MeasureUpkeep;
use App\Application\Metrics\MigrationMeasure;
use App\Application\Metrics\MigrationMeasures;
use App\Application\Metrics\Port\UpkeepReader;
use App\Application\Types\ActiveTypes;
use App\Application\Types\GetType;
use App\Domain\Migrations\MigrationState;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeId;
use App\Domain\Types\TypeName;
use App\Tests\Application\Metrics\Fake\KeptMetrics;
use App\Tests\Application\Types\Fake\InMemoryCatalogue;
use App\Tests\Application\Types\Fake\InMemoryTypes;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class MeasureUpkeepTest extends TestCase
{
    public function testEveryTypeGetsItsNumbersAlsoWhenItIsOver(): void
    {
        // GIVEN
        $metrics = new KeptMetrics();
        $upkeep = new class implements UpkeepReader {
            public function migrations(): MigrationMeasures
            {
                return new MigrationMeasures(
                    new MigrationMeasure(new TypeName('contract'), MigrationState::Copying, 10, 3, 1),
                    new MigrationMeasure(new TypeName('counterparty'), MigrationState::Waiting, null, 0, 0),
                    new MigrationMeasure(new TypeName('invoice'), MigrationState::Blocked, 10, 8, 2),
                    new MigrationMeasure(new TypeName('note'), MigrationState::Abandoned, 10, 3, 1),
                    new MigrationMeasure(new TypeName('unit'), MigrationState::Switched, 10, 10, 0),
                );
            }

            public function filesToRemove(Type $type, \DateTimeImmutable $uploadedBefore): int
            {
                return $uploadedBefore->format('Y-m-d H:i') === '2026-12-30 10:00' ? 4 : -1;
            }
        };
        $types = new InMemoryTypes();

        foreach (['contract' => 'file', 'unit' => 'integer'] as $name => $kind) {
            $definition = new TypeDefinitionParser()->parse(\sprintf('{"name": "%s", "description": "A type.", "fields": [{"name": "scan", "kind": "%s", "classification": "public", "description": "A field."}]}', $name, $kind));
            $type = Type::define(new TypeId(\sprintf('0195c1a2-7b3e-7f10-9c44-%012d', \strlen($name))), $definition, new \DateTimeImmutable());
            $type->activate();
            $types->save($type);
        }

        // WHEN
        new MeasureUpkeep($upkeep, new TypesWithFiles(new ActiveTypes(new InMemoryCatalogue(['contract', 'unit']), new GetType($types))), $metrics, new MockClock('2026-12-31 10:00:00'))();

        // THEN
        self::assertSame([
            'contract is copying: 6 left, 3 copied, 1 failed',
            'counterparty is waiting: 0 left, 0 copied, 0 failed',
            'invoice is blocked: 0 left, 8 copied, 2 failed',
            'note is abandoned: 0 left, 0 copied, 0 failed',
            'unit is switched: 0 left, 0 copied, 0 failed',
            'contract: 4 files',
            '10:00:00',
        ], $metrics->upkeep);
    }
}
