<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Console;

use App\Application\Types\CheckTypes;
use App\Application\Types\Exception\DefinitionLockTaken;
use App\Application\Types\Port\DefinitionLock;
use App\Application\Types\Port\TablesInspector;
use App\Application\Types\TablesFinding;
use App\Application\Types\TablesFindings;
use App\Application\Types\TablesProblem;
use App\Application\Types\TypeNames;
use App\Domain\Migrations\Migration;
use App\Domain\Migrations\MigrationId;
use App\Domain\Migrations\MigrationRepository;
use App\Domain\Migrations\Migrations;
use App\Domain\Migrations\WatchedChanges;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeId;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeRepository;
use App\Tests\UserInterface\Http\ApiTestCase;
use App\UserInterface\Console\CheckTypesCommand;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;

final class CheckTypesCommandTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->send('POST', '/types', '{"name": "note", "description": "A note.", "fields": [{"name": "title", "kind": "text", "classification": "public", "description": "A title."}]}');
    }

    public function testItFailsWhenSomethingIsDifferent(): void
    {
        // THEN
        self::assertSame([0, "Types: 1, differences: 0, blocked migrations: 0\n"], $this->check());

        // WHEN
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $connection->executeStatement('ALTER TABLE data_note_v1 ADD COLUMN gone INTEGER');

        // THEN
        self::assertSame([1, "note: left over: column data_note_v1.gone\nTypes: 1, differences: 1, blocked migrations: 0\n"], $this->check());
    }

    /** Nobody can write to its type until somebody corrects or abandons it. */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testItFailsWhenAMigrationWaitsForSomebody(bool $isLocked): void
    {
        // GIVEN
        $type = Type::define(new TypeId('0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b99'), new TypeDefinitionParser()->parse('{"name": "note", "description": "A note.", "fields": [{"name": "title", "kind": "text", "classification": "public", "description": "A title."}]}'), new \DateTimeImmutable());
        $types = self::createStub(TypeRepository::class);
        $types->method('find')->willReturn($type);
        $id = '0195c1a2-7b3e-7f10-9c44-000000000001';
        $migration = Migration::of(new MigrationId($id), $type->definition->name, $type->version, new \DateTimeImmutable());
        $migration->begin(0, WatchedChanges::none());
        $migration->finishCopying();
        $migration->block('Two objects do not pass.', 2);
        $migrations = self::createStub(MigrationRepository::class);
        $migrations->method('ofType')->willReturn(new Migrations($migration));
        $lock = self::createStub(DefinitionLock::class);
        $isLocked ? $lock->method('holdForLong')->willThrowException(new DefinitionLockTaken()) : $lock->method('holdForLong')->willReturnCallback(static fn(\Closure $inside): mixed => $inside());
        $inspector = self::createStub(TablesInspector::class);
        $inspector->method('together')->willReturnSelf();
        $inspector->method('names')->willReturn(new TypeNames(new TypeName('note')));
        $inspector->method('inspect')->willReturn($isLocked ? new TablesFindings(new TablesFinding(TablesProblem::Missing, 'an index')) : new TablesFindings());
        $output = new BufferedOutput();

        // WHEN
        $status = new CheckTypesCommand(new CheckTypes($inspector, $lock, $types, $migrations))($output);

        // THEN
        self::assertSame(1, $status);
        self::assertSame(
            "note: the migration $id is blocked, and nobody can write until it goes on or is abandoned: Two objects do not pass.\n"
            . ($isLocked ? "note: not checked, because a type is being changed\n" : '')
            . "Types: 1, differences: 0, blocked migrations: 1\n",
            $output->fetch(),
        );
    }

    public function testATypeThatIsBeingChangedIsNoReasonToWakeAnybody(): void
    {
        // GIVEN
        $lock = self::createStub(DefinitionLock::class);
        $lock->method('holdForLong')->willThrowException(new DefinitionLockTaken());
        $inspector = self::createStub(TablesInspector::class);
        $inspector->method('together')->willReturnSelf();
        $inspector->method('names')->willReturn(new TypeNames(new TypeName('note')));
        $command = new CheckTypesCommand(new CheckTypes($inspector, $lock, self::createStub(TypeRepository::class), self::createStub(MigrationRepository::class)));
        $output = new BufferedOutput();

        // THEN
        self::assertSame([0, "note: not checked, because a type is being changed\nTypes: 1, differences: 0, blocked migrations: 0\n"], [$command($output), $output->fetch()]);
    }

    /** @return array{int, string} */
    private function check(): array
    {
        self::assertNotNull(self::$kernel);
        $tester = new CommandTester(new Application(self::$kernel)->find('app:types:check'));

        return [$tester->execute([]), $tester->getDisplay()];
    }
}
