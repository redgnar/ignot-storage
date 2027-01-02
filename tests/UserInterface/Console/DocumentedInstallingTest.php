<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Console;

use App\Application\Diagnostics\StoreCommand;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** docs/installing.md has the settings and commands that there are. */
final class DocumentedInstallingTest extends KernelTestCase
{
    /** APP_ENV is in the image, and RoadRunner sets RR_RPC for its workers. */
    private const array NOT_TO_BE_SET = ['APP_ENV', 'RR_RPC'];

    public function testTheTableHasEverySetting(): void
    {
        // GIVEN
        preg_match_all('/^\| `([A-Z_]+)` \|/m', self::read('docs/installing.md'), $documented);

        // WHEN
        preg_match_all('/env\((?:\w+:)*([A-Z_]+)\)/', implode(array_map(self::read(...), ['config/services.yaml', 'config/packages/doctrine.yaml', 'config/packages/framework.yaml'])), $read);
        preg_match_all('/^#?([A-Z_]+)=/m', self::read('.env.dist'), $example);
        $known = [...$read[1], ...array_keys(self::ofRoadRunner())];

        // THEN
        self::assertEqualsCanonicalizing(array_values(array_diff(array_unique($known), self::NOT_TO_BE_SET)), $documented[1]);
        self::assertEqualsCanonicalizing(array_values(array_diff($example[1], self::NOT_TO_BE_SET)), $documented[1]);
    }

    public function testTheTableSaysWhatHoldsWithoutThem(): void
    {
        // GIVEN
        preg_match('/slow_request_seconds: (\d+)/', self::read('config/services.yaml'), $slow);
        $defaults = ['SLOW_REQUEST_SECONDS' => $slow[1] ?? ''] + self::ofRoadRunner();

        // THEN
        foreach ($defaults as $setting => $default) {
            self::assertMatchesRegularExpression(\sprintf('/^\| `%s` \|[^\n]*\| `%s` \|$/m', $setting, preg_quote($default, '/')), self::read('docs/installing.md'));
        }
    }

    public function testEveryCommandIsThereAndThoseThatHaveToRunAreScheduled(): void
    {
        // GIVEN
        $application = new Application(self::bootKernel());
        $document = self::read('docs/installing.md');
        preg_match_all('/bin\/console (\S+?)`?(?:\s|$)/m', $document, $named);
        preg_match_all('/(?|^\S+ \S+ \* \* \* +\S+ bin\/console (\S+)$|bin\/console (\S+) --watch$)/m', $document, $scheduled);

        // THEN
        self::assertNotEmpty($named[1]);

        foreach ($named[1] as $command) {
            self::assertTrue($application->has($command), $command);
        }

        self::assertEqualsCanonicalizing(
            ['app:diagnose', ...array_map(static fn(StoreCommand $command): string => $command->value, array_filter(StoreCommand::cases(), static fn(StoreCommand $command): bool => $command !== StoreCommand::MeasureUpkeep))],
            $scheduled[1],
        );
    }

    public function testTheDatabasesAreThoseTheTestsRunAgainst(): void
    {
        // GIVEN
        preg_match_all('/image: (?:postgres|mariadb):([\d.]+)/', self::read('docker-compose.yml'), $tested);

        // THEN
        self::assertCount(2, $tested[1]);
        self::assertStringContainsString(\sprintf('PostgreSQL %s or MariaDB %s', ...$tested[1]), self::read('docs/installing.md'));
    }

    /** @return array<string, string> what it reads from its environment, and what it takes without */
    private static function ofRoadRunner(): array
    {
        preg_match_all('/\$\{([A-Z_]+):-([^}]+)\}/', self::read('.rr.yaml'), $found);

        return array_combine($found[1], $found[2]);
    }

    private static function read(string $file): string
    {
        $text = file_get_contents(\dirname(__DIR__, 3) . '/' . $file);
        self::assertIsString($text);

        return $text;
    }
}
