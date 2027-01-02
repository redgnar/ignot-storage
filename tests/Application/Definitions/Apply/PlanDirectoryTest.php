<?php

declare(strict_types=1);

namespace App\Tests\Application\Definitions\Apply;

use App\Application\Definitions\Apply\PlanDirectory;
use App\Application\Definitions\DefinitionFinding;
use App\Application\Definitions\DefinitionPath;
use App\Application\Definitions\DirectoryPath;
use App\Application\Definitions\Exception\DirectoryNotUsable;
use App\Application\Definitions\StoreAddress;
use App\Domain\Types\TypeName;
use App\Tests\Application\Definitions\Fake\InMemoryDirectory;
use App\Tests\Application\Definitions\Fake\PlannedStore;
use Ingot\Error\MappingError;
use Ingot\JsonPointer;
use PHPUnit\Framework\TestCase;

final class PlanDirectoryTest extends TestCase
{
    public function testAFileThatIsNoJsonIsNamedOnceBesideWhatTheStoreFinds(): void
    {
        // GIVEN
        $finding = static fn(string $type): DefinitionFinding => new DefinitionFinding(DefinitionPath::of(new TypeName($type)), new MappingError(JsonPointer::root(), 'found', 'By the store.', null));
        $store = PlannedStore::inTheWay($finding('broken'), $finding('unit'));

        // WHEN
        $plan = new PlanDirectory($store, new InMemoryDirectory(['types/broken.json' => '{', 'types/unit.json' => '{}']))(new StoreAddress('https://store'), new DirectoryPath('/definitions'));

        // THEN
        self::assertSame(
            ['types/broken.json source.malformed_json', 'types/unit.json found'],
            array_map(static fn(DefinitionFinding $one): string => $one->file->value . ' ' . $one->error->code, iterator_to_array($plan->findings)),
        );
        self::assertCount(2, $store->files ?? []);
    }

    /** Nothing to do would be the answer to a path with a mistake in it. */
    public function testADirectoryWithNothingInItIsRefused(): void
    {
        // THEN
        $this->expectException(DirectoryNotUsable::class);
        $this->expectExceptionMessage('/definition: There are no types, profiles or migrations in it.');

        // WHEN
        new PlanDirectory(PlannedStore::with(), new InMemoryDirectory())(new StoreAddress('https://store'), new DirectoryPath('/definition'));
    }
}
