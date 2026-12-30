<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types;

use App\Domain\Files\FileSize;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\DecimalPrecision;
use App\Domain\Types\Field\DecimalScale;
use App\Domain\Types\Field\FileMaxSize;
use App\Domain\Types\Field\MaxItems;
use App\Domain\Types\Field\TextMaxLength;
use App\Domain\Types\Field\TextMinLength;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\MinorVersion;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class NumbersTest extends TestCase
{
    /** @param class-string<FileMaxSize|FileSize|MajorVersion|MaxItems|TextMinLength|TextMaxLength|MinorVersion|DecimalPrecision|DecimalScale> $class */
    #[TestWith([MajorVersion::class, 1])]
    #[TestWith([MinorVersion::class, 0])]
    #[TestWith([DecimalPrecision::class, 1])]
    #[TestWith([DecimalPrecision::class, 15])]
    #[TestWith([DecimalScale::class, 0])]
    #[TestWith([TextMinLength::class, 0])]
    #[TestWith([TextMinLength::class, 1_000_000])]
    #[TestWith([TextMaxLength::class, 1])]
    #[TestWith([TextMaxLength::class, 1_000_000])]
    #[TestWith([DecimalScale::class, 15])]
    #[TestWith([MaxItems::class, 1])]
    #[TestWith([MaxItems::class, 1000])]
    #[TestWith([FileMaxSize::class, 1])]
    #[TestWith([FileMaxSize::class, 67_108_864])]
    #[TestWith([FileSize::class, 0])]
    public function testItKeepsANumberWithinItsLimits(string $class, int $value): void
    {
        // WHEN
        $number = new $class($value);

        // THEN
        self::assertSame($value, $number->value);
    }

    /** @param class-string<FileMaxSize|FileSize|MajorVersion|MaxItems|TextMinLength|TextMaxLength|MinorVersion|DecimalPrecision|DecimalScale> $class */
    #[TestWith([MajorVersion::class, 0, 'A major version is at least 1.'])]
    #[TestWith([MinorVersion::class, -1, 'A minor version is at least 0.'])]
    #[TestWith([DecimalPrecision::class, 0, 'A precision is from 1 to 15.'])]
    #[TestWith([DecimalPrecision::class, 16, 'A precision is from 1 to 15.'])]
    #[TestWith([TextMinLength::class, -1, 'The lowest length of a text is from 0 to 1000000.'])]
    #[TestWith([TextMinLength::class, 1_000_001, 'The lowest length of a text is from 0 to 1000000.'])]
    #[TestWith([TextMaxLength::class, 0, 'The length of a text is from 1 to 1000000.'])]
    #[TestWith([TextMaxLength::class, 1_000_001, 'The length of a text is from 1 to 1000000.'])]
    #[TestWith([DecimalScale::class, -1, 'A scale is from 0 to 15.'])]
    #[TestWith([DecimalScale::class, 16, 'A scale is from 0 to 15.'])]
    #[TestWith([MaxItems::class, 0, 'The number of entries of a list is from 1 to 1000.'])]
    #[TestWith([MaxItems::class, 1001, 'The number of entries of a list is from 1 to 1000.'])]
    #[TestWith([FileMaxSize::class, 0, 'The size of a file is limited to 1 to 67108864 bytes.'])]
    #[TestWith([FileMaxSize::class, 67_108_865, 'The size of a file is limited to 1 to 67108864 bytes.'])]
    #[TestWith([FileSize::class, -1, 'The size of a file is not negative.'])]
    public function testItRefusesANumberOutsideThem(string $class, int $value, string $message): void
    {
        // THEN
        $this->expectExceptionObject(new ValueNotValid($message));

        // WHEN
        new $class($value);
    }
}
