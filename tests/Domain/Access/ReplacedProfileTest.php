<?php

declare(strict_types=1);

namespace App\Tests\Domain\Access;

use App\Domain\Access\CheckedVersions;
use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\Profile;
use App\Domain\Access\ProfileName;
use App\Domain\Access\ReplacedProfile;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\MajorVersion;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReplacedProfileTest extends TestCase
{
    private const string PROFILE = '{"description": "A.", "types": {"unit": {}, "contract": {}}}';

    #[DataProvider('saved')]
    public function testItSaysWhetherAnythingIsNew(bool $same, ?Profile $former): void
    {
        // GIVEN
        $new = self::profile(self::PROFILE, unit: 2);

        // THEN
        self::assertSame($same, new ReplacedProfile(new RevisionNumber(3), $former)->saysTheSameAs($new));
    }

    /** @return iterable<string, array{bool, Profile|null}> */
    public static function saved(): iterable
    {
        yield 'the same' => [true, self::profile(self::PROFILE, unit: 2)];
        yield 'for a version before a migration' => [false, self::profile(self::PROFILE, unit: 1)];
        yield 'another description' => [false, self::profile('{"description": "B.", "types": {"unit": {}, "contract": {}}}', unit: 2)];
        yield 'another type' => [false, self::profile('{"description": "A.", "types": {"unit": {}}}', unit: 2)];
        yield 'one that cannot be understood' => [false, null];
    }

    private static function profile(string $json, int $unit): Profile
    {
        return new AccessDocuments()->profile($json)->named(new ProfileName('worker'), new CheckedVersions(['unit' => new MajorVersion($unit), 'contract' => new MajorVersion(1)]));
    }
}
