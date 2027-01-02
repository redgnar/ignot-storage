<?php

declare(strict_types=1);

namespace App\Tests\UserInterface;

use PHPUnit\Framework\TestCase;

/** The badges of README.md say what the files they lead to say. */
final class DocumentedBadgesTest extends TestCase
{
    public function testTheyRepeatTheConfiguration(): void
    {
        // GIVEN
        preg_match_all('~^\[!\[[^]]+\]\(https://img\.shields\.io/badge/([^)?]+)[^)]*\)\]\(([^)#]+)[^)]*\)$~m', self::read('README.md'), $badges);
        $texts = array_combine($badges[2], array_map(rawurldecode(...), $badges[1]));

        // WHEN
        $php = self::found('/"php": ">=([\d.]+)"/', 'composer.json');
        $level = self::found('/level: (\w+)/', 'phpstan.neon.dist');
        $msi = self::found('/"minCoveredMsi": (\d+)/', 'infection.json5');
        $mutated = self::found('/"directories": \["src\/(\w+)"\]/', 'infection.json5');
        $style = self::found("/'@(PER-CS)' => true/", '.php-cs-fixer.dist.php');
        $license = self::found('/"license": "([^"]+)"/', 'composer.json');

        // THEN
        self::assertSame([
            'composer.json' => \sprintf('php-≥ %s-777BB4', $php),
            'docs/installing.md' => 'databases-PostgreSQL | MariaDB | SQLite-336791',
            'phpstan.neon.dist' => \sprintf('PHPStan-level %s + strict-brightgreen', $level),
            'deptrac.yaml' => 'layers-checked by Deptrac-brightgreen',
            'infection.json5' => \sprintf('Infection-%s, covered MSI %d%%-blue', strtolower($mutated), $msi),
            '.php-cs-fixer.dist.php' => \sprintf('code style-%s-blue', str_replace('-', '--', $style)),
            'LICENSE' => \sprintf('license-%s-lightgrey', $license),
        ], $texts);
        self::assertStringContainsString('phpstan-strict-rules/rules.neon', self::read('phpstan.neon.dist'));
        self::assertStringStartsWith($license . ' License', self::read('LICENSE'));
    }

    private static function found(string $pattern, string $file): string
    {
        return preg_match($pattern, self::read($file), $found) === 1 ? $found[1] : self::fail(\sprintf('%s does not say it.', $file));
    }

    private static function read(string $file): string
    {
        $text = file_get_contents(\dirname(__DIR__, 2) . '/' . $file);
        self::assertIsString($text);

        return $text;
    }
}
