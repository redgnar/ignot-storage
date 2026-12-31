<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Console;

use App\Tests\UserInterface\Http\ApiTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

final class RefreshTablesCommandTest extends ApiTestCase
{
    public function testEveryTypeHasALine(): void
    {
        // GIVEN
        foreach (['unit', 'contract'] as $name) {
            $this->send('POST', '/types', \sprintf('{"name": "%s", "description": "One.", "fields": [{"name": "a", "kind": "text", "classification": "public", "description": "A."}]}', $name));
        }

        $command = new CommandTester(new Application(self::$kernel ?? self::fail('There is no kernel.'))->find('app:tables:refresh'));

        // WHEN
        $code = $command->execute([]);

        // THEN
        self::assertSame(0, $code);
        self::assertMatchesRegularExpression('/^contract: \d+\.\d s\nunit: \d+\.\d s\n$/', $command->getDisplay());
    }
}
