<?php

declare(strict_types=1);

namespace ContractRegister\Tests;

use ContractRegister\Kernel;
use ContractRegister\Register\GeneratedRegister;
use ContractRegister\Store\ObjectType;
use ContractRegister\Store\ReadingProfile;
use PHPUnit\Framework\Assert;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Process\Process;

/** The real store on an empty database of its own. */
final readonly class RunningStore
{
    public const string URL = 'http://127.0.0.1:8098';

    private const int COUNTERPARTIES = 120;

    private Process $process;
    private string $database;

    /** @var array<string, string> */
    private array $environment;

    public function __construct()
    {
        $this->database = sys_get_temp_dir() . '/' . uniqid('contract_register', true) . '.db';
        $store = \dirname(__DIR__, 3);
        $environment = $this->environment = [
            'APP_ENV' => 'test',
            'DOOR' => 'management',
            'TRUSTED_CALLERS' => 'network',
            'DATABASE_URL' => 'sqlite:///' . $this->database,
        ];
        new Process(['bin/console', 'doctrine:migrations:migrate', '--no-interaction'], $store, $environment)->mustRun();
        $this->process = new Process(['rr', 'serve', '-o', 'http.address=127.0.0.1:8098'], $store, $environment, timeout: null);
        $this->process->start();
        $deadline = microtime(true) + 30;

        while (@fsockopen('127.0.0.1', 8098) === false) {
            if (!$this->process->isRunning() || microtime(true) > $deadline) {
                throw new \LogicException('The store did not start: ' . $this->process->getOutput() . $this->process->getErrorOutput());
            }

            usleep(20_000);
        }
    }

    /** What brings a migration to its end, once. */
    public function runMigrations(): Process
    {
        $run = new Process(['bin/console', 'app:migrations:run'], \dirname(__DIR__, 3), $this->environment, timeout: 100);
        $run->start();

        return $run;
    }

    /**
     * With the command of the store.
     *
     * @return string what it says
     */
    public function apply(string $directory, string $option, int $status = 0): string
    {
        $run = new Process(['bin/console', 'app:definitions:apply', \dirname(__DIR__) . '/' . $directory, '--store=' . self::URL, $option], \dirname(__DIR__, 3), ['SHELL_VERBOSITY' => '0'] + $this->environment, timeout: 100);
        Assert::assertSame($status, $run->run(), $run->getOutput() . $run->getErrorOutput());

        return $run->getOutput();
    }

    /** With the made-up register. */
    public static function filled(): self
    {
        $_SERVER['STORE_URL'] = self::URL;
        $store = new self();
        $store->apply('definitions', '--yes');
        self::command(['command' => 'register:generate', '--counterparties' => (string) self::COUNTERPARTIES]);

        return $store;
    }

    /**
     * @param array<string, string|bool> $input
     *
     * @return string what a command of the example says
     */
    public static function command(array $input): string
    {
        $application = new Application(new Kernel('test', true));
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        Assert::assertSame(0, $tester->run($input), $tester->getDisplay());

        return (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
    }

    /**
     * As a browser sends it, for an employee of a unit with contracts.
     *
     * @return array{employee: string, profile: string}
     */
    public static function chosen(ReadingProfile $profile): array
    {
        $employees = [];

        foreach (new GeneratedRegister(self::COUNTERPARTIES, 1)->batches() as $batch) {
            foreach ($batch as $object) {
                $unit = $object->content['unit'] ?? null;

                if ($object->type === ObjectType::Employee && \is_string($unit)) {
                    $employees[$unit] = $object->id->value;
                } elseif ($object->type === ObjectType::Contract && \is_string($unit)) {
                    return ['employee' => $employees[$unit], 'profile' => $profile->value];
                }
            }
        }

        throw new \LogicException('There is no contract.');
    }

    public function stop(): void
    {
        $this->process->stop();

        foreach (['', '-wal', '-shm'] as $suffix) {
            @unlink($this->database . $suffix);
        }
    }
}
