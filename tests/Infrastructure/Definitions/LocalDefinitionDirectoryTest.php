<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Definitions;

use App\Application\Definitions\DefinitionJson;
use App\Application\Definitions\DefinitionKind;
use App\Application\Definitions\DefinitionPath;
use App\Application\Definitions\DirectoryPath;
use App\Application\Definitions\Exception\DirectoryNotUsable;
use App\Infrastructure\Definitions\LocalDefinitionDirectory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class LocalDefinitionDirectoryTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/definitions-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        new Process(['rm', '-rf', $this->directory])->mustRun();
    }

    public function testItReadsWhatItWrote(): void
    {
        // GIVEN
        $directory = new LocalDefinitionDirectory(new DirectoryPath($this->directory));
        $unit = new DefinitionPath(DefinitionKind::Type, 'unit');
        self::assertSame([0, null], [\count($directory->paths()), $directory->read($unit)]);

        // WHEN
        $directory->write($unit, new DefinitionJson('{"name":"a"}'));
        $directory->write($unit, new DefinitionJson('{"name":"Ä/b","empty":{},"min":1.0,"text":"    x","fields":[{"name":1}]}'));
        $directory->write(new DefinitionPath(DefinitionKind::Profile, 'staff'), new DefinitionJson('{}'));

        // THEN
        self::assertSame("{\n  \"name\": \"Ä/b\",\n  \"empty\": {},\n  \"min\": 1.0,\n  \"text\": \"    x\",\n  \"fields\": [\n    {\n      \"name\": 1\n    }\n  ]\n}\n", $directory->read($unit)?->text);
        self::assertSame(['.', '..', 'unit.json'], scandir($this->directory . '/types'));
        self::assertSame(['types/unit.json', 'profiles/staff.json'], self::paths($directory));
        self::assertSame(0o666 & ~umask(), (int) fileperms($this->directory . '/types/unit.json') & 0o777);
    }

    public function testItLeavesOutWhatIsNoDefinition(): void
    {
        // GIVEN
        mkdir($this->directory . '/types/old.json', recursive: true);

        foreach (['b.json', 'a.json', '.hidden.json', 'readme.md', 'Not a name.json'] as $name) {
            file_put_contents($this->directory . '/types/' . $name, '{}');
        }

        // THEN
        self::assertSame(['types/Not a name.json', 'types/a.json', 'types/b.json'], self::paths(new LocalDefinitionDirectory(new DirectoryPath($this->directory))));
    }

    public function testMigrationsAreInDirectoriesOfTheirTypes(): void
    {
        // GIVEN
        $directory = new LocalDefinitionDirectory(new DirectoryPath($this->directory));
        $directory->write(DefinitionPath::migration('work', '1'), new DefinitionJson('{"n":1}'));
        $directory->write(DefinitionPath::migration('unit', '02-b'), new DefinitionJson('{}'));
        mkdir($this->directory . '/migrations/.git');
        file_put_contents($this->directory . '/migrations/.git/a.json', '{}');
        file_put_contents($this->directory . '/migrations/readme.md', 'x');

        // THEN
        self::assertSame(['migrations/unit/02-b.json', 'migrations/work/1.json'], self::paths($directory));
        self::assertSame("{\n  \"n\": 1\n}\n", $directory->read(DefinitionPath::migration('work', '1'))?->text);
    }

    public function testWhatCannotBeWrittenIsNamed(): void
    {
        // GIVEN
        mkdir($this->directory);
        file_put_contents($this->directory . '/types', 'a file where the directory should be');

        // THEN
        $this->expectException(DirectoryNotUsable::class);
        $this->expectExceptionMessage('types: mkdir(): File exists');
        new LocalDefinitionDirectory(new DirectoryPath($this->directory))->write(new DefinitionPath(DefinitionKind::Type, 'unit'), new DefinitionJson('{}'));
    }

    /** @return list<string> */
    private static function paths(LocalDefinitionDirectory $directory): array
    {
        return array_map(static fn(DefinitionPath $path): string => $path->value, iterator_to_array($directory->paths(), false));
    }
}
