<?php

declare(strict_types=1);

namespace App\Tests;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

trait MigratesDatabase
{
    protected static function migrate(): void
    {
        self::assertNotNull(self::$kernel);
        $console = new Application(self::$kernel);
        $console->setAutoExit(false);
        $output = new BufferedOutput();
        $status = $console->run(new ArrayInput(['command' => 'doctrine:migrations:migrate', '--no-interaction' => true]), $output);
        self::assertSame(0, $status, $output->fetch());
    }
}
