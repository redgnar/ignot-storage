<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Tests\StoredAccess;
use Symfony\Component\Process\Process;

/** The commands as they are run, against a server. */
final class DefinitionsTest extends ObjectsConformanceTestCase
{
    private string $directory;

    private ?RunningServer $server = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir() . '/definitions-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        new Process(['rm', '-rf', $this->directory])->mustRun();
        parent::tearDown();
    }

    public function testWhatWasExportedIsNotWrittenAgain(): void
    {
        // GIVEN
        $this->plant();
        $this->server = new RunningServer('http.pool.num_workers=1');

        // WHEN
        $first = $this->execute('app:definitions:export');
        $files = $this->files();
        $second = $this->execute('app:definitions:export');

        // THEN
        self::assertSame([0, "written: types/contract.json\nwritten: types/unit.json\nwritten: profiles/staff.json\nLookups of the store that were left out (--with-lookups writes them): contract\nWritten: 3, as they were: 0\n"], $first);
        self::assertSame([0, "Lookups of the store that were left out (--with-lookups writes them): contract\nWritten: 0, as they were: 3\n"], $second);
        self::assertSame($files, $this->files());
        self::assertSame(['types/contract.json', 'types/unit.json', 'profiles/staff.json'], array_keys($files));
    }

    private function plant(): void
    {
        $this->define('unit', [
            self::field('name', ['kind' => 'text', 'max_length' => 20, 'filterable' => true], 'public'),
            self::field('place', ['kind' => 'structure', 'fields' => [self::field('city', ['kind' => 'text']), self::field('height', ['kind' => 'decimal', 'precision' => 6, 'scale' => 2, 'min' => 0.5])]]),
        ]);
        $this->define('contract', [
            self::field('number', ['kind' => 'integer', 'filterable' => true, 'min' => 1], 'public'),
            self::field('unit', ['kind' => 'reference', 'to' => 'unit', 'filterable' => true, 'on_delete' => 'clear']),
            self::field('state', ['kind' => 'choice', 'options' => ['1', '01']]),
            self::field('tags', ['kind' => 'list', 'of' => ['kind' => 'text', 'max_length' => 5]]),
        ], versioned: true, lookups: [['equal' => ['unit'], 'sort' => 'number']]);
        StoredAccess::in(self::getContainer())->token('staff', ['unit' => ['classifications' => ['public' => 'show']], 'contract' => ['fields' => ['state' => 'show']]]);
    }

    /**
     * @param array<string, mixed> $kind
     *
     * @return array<string, mixed>
     */
    private static function field(string $name, array $kind, string $classification = 'internal'): array
    {
        return ['name' => $name, 'classification' => $classification, 'description' => 'A field.'] + $kind;
    }

    /** @return array{int|null, string} */
    private function execute(string $command, string ...$options): array
    {
        $process = new Process(['php', 'bin/console', $command, $this->directory, '--store=http://127.0.0.1:8099', ...$options], \dirname(__DIR__, 2), ['SHELL_VERBOSITY' => '0']);
        $process->run();

        return [$process->getExitCode(), $process->getOutput() . $process->getErrorOutput()];
    }

    /** @return array<string, string> */
    private function files(): array
    {
        $files = [];

        foreach (['types', 'profiles'] as $kind) {
            foreach ((array) glob($this->directory . '/' . $kind . '/*') as $path) {
                $files[$kind . '/' . basename((string) $path)] = (string) file_get_contents((string) $path);
            }
        }

        return $files;
    }
}
