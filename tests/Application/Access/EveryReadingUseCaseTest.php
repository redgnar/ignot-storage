<?php

declare(strict_types=1);

namespace App\Tests\Application\Access;

use App\Application\Access\Reader;
use App\Application\Definitions\DefinedNames;
use App\Application\Definitions\GetDefinitions;
use App\Application\Definitions\OrderTypes;
use App\Application\Definitions\PlanDefinitions;
use App\Application\Files\CheckFiles;
use App\Application\Files\Port\FileReader;
use App\Application\Migrations\AdvanceMigration;
use App\Application\Migrations\CopyObjects;
use App\Application\Migrations\LostTargets;
use App\Application\Migrations\Port\FailedObjectStore;
use App\Application\Migrations\SwitchVersion;
use App\Application\Migrations\TryMigration;
use App\Application\Objects\DeleteObject;
use App\Application\Objects\FitRevision;
use App\Application\Objects\LookBackAtDeletion;
use App\Application\Objects\Port\AuditReader;
use App\Application\Objects\Port\ChangeReader;
use App\Application\Objects\Port\ObjectReader;
use App\Application\Objects\Port\ObjectRegistry;
use App\Application\Objects\Port\PointingFieldReader;
use App\Application\Objects\Port\RevisionReader;
use App\Application\Objects\ReadSelection;
use App\Application\Types\ActiveTypes;
use App\Application\Types\ChangeType;
use App\Application\Types\Port\TypeCatalogue;
use PHPUnit\Framework\TestCase;

final class EveryReadingUseCaseTest extends TestCase
{
    private const array READING = [AuditReader::class, ChangeReader::class, DefinedNames::class, FailedObjectStore::class, FileReader::class, ObjectReader::class, ObjectRegistry::class, PointingFieldReader::class, RevisionReader::class, TypeCatalogue::class];

    /** Writes and migrations, the upkeep, the definitions as a whole at the management door, and the second half of reading, which gets its types from the first. */
    private const array EXEMPT = [ActiveTypes::class, AdvanceMigration::class, ChangeType::class, CheckFiles::class, CopyObjects::class, DeleteObject::class, FitRevision::class, GetDefinitions::class, LookBackAtDeletion::class, LostTargets::class, OrderTypes::class, PlanDefinitions::class, ReadSelection::class, SwitchVersion::class, TryMigration::class];

    public function testAUseCaseThatReadsIsToldWhoReads(): void
    {
        // GIVEN
        $found = [];

        foreach (self::sources('Application') as $file) {
            $class = 'App\\' . strtr(substr($file, \strlen(self::root()), -4), '/', '\\');

            if (!class_exists($class) || !method_exists($class, '__invoke')) {
                continue;
            }

            $reads = array_filter(
                new \ReflectionClass($class)->getConstructor()?->getParameters() ?? [],
                static fn(\ReflectionParameter $used): bool => array_any(self::READING, static fn(string $port): bool => is_a((string) $used->getType(), $port, true)),
            );

            // THEN
            if ($reads !== [] && !\in_array($class, self::EXEMPT, true)) {
                self::assertSame(Reader::class, (string) (new \ReflectionMethod($class, '__invoke')->getParameters()[0] ?? null)?->getType(), $class);
                $found[] = $class;
            }
        }

        self::assertGreaterThan(8, \count($found));
    }

    public function testOnlyWhatIsNoAnswerReachesEverything(): void
    {
        // GIVEN
        $everything = [];

        // WHEN
        foreach ([...self::sources('Application'), ...self::sources('Infrastructure'), ...self::sources('UserInterface')] as $file) {
            if (preg_match('/VisibleType::(everything|by)\(/', (string) file_get_contents($file)) === 1) {
                $everything[] = substr($file, \strlen(self::root()));
            }
        }

        // THEN
        sort($everything);
        self::assertSame(['Application/Access/VisibleTypes.php', 'Application/Files/CheckFiles.php', 'Application/Migrations/CopyObjects.php', 'Application/Migrations/TryMigration.php', 'Application/Objects/FitRevision.php', 'Application/Objects/LookBackAtDeletion.php', 'Infrastructure/Persistence/DbalObjectRepository.php'], $everything);
    }

    /** @return iterable<string> */
    private static function sources(string $layer): iterable
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::root() . $layer, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                yield $file->getPathname();
            }
        }
    }

    private static function root(): string
    {
        return \dirname(__DIR__, 3) . '/src/';
    }
}
