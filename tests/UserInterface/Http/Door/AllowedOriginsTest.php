<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Door;

use App\UserInterface\Http\Door\AllowedOrigins;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class AllowedOriginsTest extends TestCase
{
    public function testOnlyTheOriginsThatAreWrittenOutAreAllowed(): void
    {
        // WHEN
        $origins = AllowedOrigins::fromSetting('https://register.example.org,http://localhost:5173,https://xn--d1abbgf6aiiy.example');

        // THEN
        self::assertTrue($origins->areSome());

        foreach (['https://register.example.org', 'http://localhost:5173', 'https://xn--d1abbgf6aiiy.example'] as $allowed) {
            self::assertTrue($origins->allow($allowed), $allowed);
        }

        foreach (['', '*', 'null', 'http://register.example.org', 'https://register.example.org:8443', 'https://register.example.org.evil.example', 'https://evil.register.example.org', 'https://register.example.org/', 'HTTPS://REGISTER.EXAMPLE.ORG', 'http://localhost'] as $other) {
            self::assertFalse($origins->allow($other), $other);
        }
    }

    public function testWithoutTheSettingThereAreNone(): void
    {
        // WHEN
        $origins = AllowedOrigins::fromSetting('');

        // THEN
        self::assertSame([false, false], [$origins->areSome(), $origins->allow('')]);
    }

    #[TestWith(['*', 1])]
    #[TestWith(['null', 1])]
    #[TestWith(['https://a.example,*', 2])]
    #[TestWith(['https://a.example,', 2])]
    #[TestWith(['https://a.example, https://b.example', 2])]
    #[TestWith(["https://a.example\n", 1])]
    #[TestWith(['https://*.example.org', 1])]
    #[TestWith(['https://a.example/', 1])]
    #[TestWith(['https://a.example/page', 1])]
    #[TestWith(['https://A.example', 1])]
    #[TestWith(['https://a.example:443', 1])]
    #[TestWith(['http://a.example:80', 1])]
    #[TestWith(['https://user@a.example', 1])]
    #[TestWith(['a.example', 1])]
    #[TestWith(['ftp://a.example', 1])]
    public function testWhatNoBrowserSendsIsRefused(string $setting, int $entry): void
    {
        // THEN
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('Entry %d of ALLOWED_ORIGINS', $entry));

        // WHEN
        AllowedOrigins::fromSetting($setting);
    }
}
