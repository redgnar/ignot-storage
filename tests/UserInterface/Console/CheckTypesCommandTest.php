<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Console;

use App\Application\Types\CheckTypes;
use App\Application\Types\Exception\DefinitionLockTaken;
use App\Application\Types\Port\DefinitionLock;
use App\Application\Types\Port\TablesInspector;
use App\Application\Types\TypeNames;
use App\Domain\Migrations\MigrationRepository;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeRepository;
use App\Tests\UserInterface\Http\ApiTestCase;
use App\UserInterface\Console\CheckTypesCommand;
use Doctrine\DBAL\Connection;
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
        self::assertSame([0, "Types: 1, differences: 0\n"], $this->check());

        // WHEN
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $connection->executeStatement('ALTER TABLE data_note_v1 ADD COLUMN gone INTEGER');

        // THEN
        self::assertSame([1, "note: left over: column data_note_v1.gone\nTypes: 1, differences: 1\n"], $this->check());
    }

    public function testATypeThatIsBeingChangedIsNoReasonToWakeAnybody(): void
    {
        // GIVEN
        $lock = self::createStub(DefinitionLock::class);
        $lock->method('holdForLong')->willThrowException(new DefinitionLockTaken());
        $inspector = self::createStub(TablesInspector::class);
        $inspector->method('names')->willReturn(new TypeNames(new TypeName('note')));
        $command = new CheckTypesCommand(new CheckTypes($inspector, $lock, self::createStub(TypeRepository::class), self::createStub(MigrationRepository::class)));
        $output = new BufferedOutput();

        // THEN
        self::assertSame([0, "note: not checked, because a type is being changed\nTypes: 1, differences: 0\n"], [$command($output), $output->fetch()]);
    }

    /** @return array{int, string} */
    private function check(): array
    {
        self::assertNotNull(self::$kernel);
        $tester = new CommandTester(new Application(self::$kernel)->find('app:types:check'));

        return [$tester->execute([]), $tester->getDisplay()];
    }
}
