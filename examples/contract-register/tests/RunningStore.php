<?php

declare(strict_types=1);

namespace ContractRegister\Tests;

use ContractRegister\Kernel;
use PHPUnit\Framework\Assert;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Process\Process;

/** The real store on an empty database of its own. */
final readonly class RunningStore
{
    public const string URL = 'http://127.0.0.1:8098';

    private Process $process;
    private string $database;

    public function __construct()
    {
        $this->database = sys_get_temp_dir() . '/' . uniqid('contract_register', true) . '.db';
        $store = \dirname(__DIR__, 3);
        $environment = [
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

    /** With the made-up register of 120 counterparties. */
    public static function filled(): self
    {
        $_SERVER['STORE_URL'] = self::URL;
        $store = new self();
        $application = new Application(new Kernel('test', true));
        $application->setAutoExit(false);

        foreach ([['command' => 'register:types'], ['command' => 'register:profiles'], ['command' => 'register:generate', '--counterparties' => '120']] as $command) {
            Assert::assertSame(0, new ApplicationTester($application)->run($command));
        }

        return $store;
    }

    public function stop(): void
    {
        $this->process->stop();

        foreach (['', '-wal', '-shm'] as $suffix) {
            @unlink($this->database . $suffix);
        }
    }
}
