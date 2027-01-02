<?php

declare(strict_types=1);

namespace App\Tests\Application\Definitions;

use App\Application\Definitions\DefinitionsCursor;
use App\Application\Definitions\DirectoryPath;
use App\Application\Definitions\StoreAddress;
use App\Domain\Types\Exception\ValueNotValid;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class DefinitionsCursorTest extends TestCase
{
    #[TestWith(['types/unit'])]
    #[TestWith(['profiles/a_v1_b'])]
    public function testItIsReadAsItWasWritten(string $text): void
    {
        self::assertSame($text, DefinitionsCursor::parse($text)->toString());
    }

    #[TestWith([''])]
    #[TestWith(['unit'])]
    #[TestWith(['units/unit'])]
    #[TestWith(['types/'])]
    #[TestWith(['types/a/b'])]
    #[TestWith(['types/a_v1_b'])]
    public function testAnythingElseIsRefused(string $text): void
    {
        $this->expectException(ValueNotValid::class);
        DefinitionsCursor::parse($text);
    }

    #[TestWith(['https://store.internal', 'https://store.internal'])]
    #[TestWith(['http://127.0.0.1:8001/', 'http://127.0.0.1:8001'])]
    #[TestWith(['https://gateway/store/', 'https://gateway/store'])]
    public function testTheAddressOfAStoreHasNoSlashAtItsEnd(string $address, string $value): void
    {
        self::assertSame($value, new StoreAddress($address)->value);
    }

    #[TestWith([''])]
    #[TestWith(['store.internal'])]
    #[TestWith(['ftp://store'])]
    #[TestWith(['https://store?door=public'])]
    #[TestWith(['https://somebody:secret@store'])]
    #[TestWith(["https://store\n"])]
    public function testAnAddressThatIsNoneIsRefused(string $address): void
    {
        $this->expectException(ValueNotValid::class);
        new StoreAddress($address);
    }

    #[TestWith([''])]
    #[TestWith(["a\0b"])]
    public function testADirectoryNeedsAName(string $path): void
    {
        $this->expectException(ValueNotValid::class);
        new DirectoryPath($path);
    }
}
