<?php

declare(strict_types=1);

namespace App\Tests\Application\Access;

use App\Domain\Access\FileScope;
use App\Domain\Access\TokenLifetime;
use App\Domain\Access\Visibility;
use App\Domain\Types\Field\MaskedField;

final class DocumentedAccessTest extends AccessTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['unit', 'employee', 'contract_category', 'counterparty', 'contract'] as $number => $type) {
            $definition = json_decode(self::read(\sprintf('examples/contract-register/definitions/types/%s.json', $type)), true, flags: \JSON_THROW_ON_ERROR);
            self::assertIsArray($definition);
            self::assertIsArray($definition['fields']);
            $definition['fields'][] = ['name' => 'scan', 'kind' => 'file', 'classification' => 'internal', 'description' => 'A scan.'];
            $this->define(json_encode($definition, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION));
        }
    }

    public function testTheDocumentedProfileAndTokensAreAccepted(): void
    {
        // GIVEN
        [$profile, $token, $forAFile, $writing] = self::examples();

        // WHEN
        $new = $this->save('unit_worker', $profile);

        // THEN
        self::assertTrue($new->isNew);
        self::assertTrue($this->save('unit_writer', $writing)->isNew);
        self::assertSame('2026-12-31 12:15:00', $this->issue($token)->endsAt->format('Y-m-d H:i:s'));
        self::assertSame('2026-12-31 12:01:00', $this->issue($forAFile)->endsAt->format('Y-m-d H:i:s'));
    }

    public function testTheDocumentListsExactlyTheWordsThereAre(): void
    {
        // WHEN
        preg_match_all('/^\| `(\w+)` \|/m', self::read('docs/access.md'), $rows);

        // THEN
        self::assertSame(array_column(Visibility::cases(), 'value'), $rows[1]);
    }

    public function testTheDocumentedTimesAreThoseOfTheCode(): void
    {
        self::assertStringContainsString(\sprintf('seconds: %d unless it is given, and %d at most', TokenLifetime::USUAL, TokenLifetime::MAX), self::read('docs/access.md'));
        self::assertStringContainsString(\sprintf('valid for %d seconds unless `valid_for` says otherwise, and for %d at most', FileScope::USUAL_LIFETIME, FileScope::MAX_LIFETIME), self::read('docs/access.md'));
    }

    public function testTheDocumentedMaskIsThatOfTheCode(): void
    {
        self::assertStringContainsString(\sprintf('| a text of %d characters or more |', MaskedField::LEAST_CHARACTERS), self::read('docs/access.md'));
    }

    /** @return list<string> */
    private static function examples(): array
    {
        self::assertSame(4, preg_match_all('/```json\n(.+?)```/s', self::read('docs/access.md'), $examples));

        return $examples[1];
    }

    private static function read(string $path): string
    {
        $content = file_get_contents(\dirname(__DIR__, 3) . '/' . $path);
        self::assertIsString($content);

        return $content;
    }
}
