<?php

declare(strict_types=1);

namespace App\Tests\Domain\Files;

use App\Domain\Files\Exception\FileIdTaken;
use App\Domain\Files\Exception\FileNotAvailable;
use App\Domain\Files\FileFacts;
use App\Domain\Files\FileHash;
use App\Domain\Files\FileId;
use App\Domain\Files\FileName;
use App\Domain\Files\FileSize;
use App\Domain\Files\FileState;
use App\Domain\Files\StoredFile;
use App\Domain\Files\StoredFiles;
use App\Domain\Objects\Authorship;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Field\MediaType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class StoredFileTest extends TestCase
{
    private const string ID = '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11';

    public function testItIsStoredOnceItsBytesAreThere(): void
    {
        // GIVEN
        $file = self::file();
        $before = $file->isStored();

        // WHEN
        $file->complete();

        // THEN
        self::assertSame([false, true], [$before, $file->isStored()]);
    }

    public function testTheSameFileCanBeSentAgainAndHasNewTimeUntilAnObjectHasIt(): void
    {
        // GIVEN
        $file = self::file();

        // WHEN
        $file->uploadAgain(new FieldPath('scan'), self::facts(), self::authorship('2027-01-02'));
        $unclaimed = $file->uploaded->at;
        $file->complete();
        $file->giveTo(self::object(1), new FieldPath('scan'));
        $file->uploadAgain(new FieldPath('scan'), self::facts(), self::authorship('2027-01-03'));

        // THEN
        self::assertEquals([new \DateTimeImmutable('2027-01-02'), new \DateTimeImmutable('2027-01-02')], [$unclaimed, $file->uploaded->at]);
    }

    #[TestWith(['photo', 'a.pdf', 'application/pdf', 3, 'a'])]
    #[TestWith(['scan', 'b.pdf', 'application/pdf', 3, 'a'])]
    #[TestWith(['scan', 'a.pdf', 'text/plain', 3, 'a'])]
    #[TestWith(['scan', 'a.pdf', 'application/pdf', 4, 'a'])]
    #[TestWith(['scan', 'a.pdf', 'application/pdf', 3, 'b'])]
    public function testAnotherFileCannotTakeItsId(string $field, string $name, string $mediaType, int $size, string $digit): void
    {
        // GIVEN
        $file = self::file();

        // THEN
        $this->expectException(FileIdTaken::class);
        $this->expectExceptionMessage('The id "' . self::ID . '" belongs to another file');

        // WHEN
        $file->uploadAgain(new FieldPath($field), self::facts($name, $mediaType, $size, $digit), self::authorship('2026-12-30'));
    }

    public function testItBelongsToTheObjectThatNamedItFirst(): void
    {
        // GIVEN
        $file = self::file();
        $file->complete();

        // WHEN
        $new = [$file->giveTo(self::object(1), new FieldPath('scan')), $file->giveTo(self::object(1), new FieldPath('scan'))];

        // THEN
        self::assertSame([true, false], $new);
        self::assertEquals(self::object(1), $file->object);
    }

    /** @param int|null $owner null when no object has it */
    #[TestWith([false, null, 'scan', 'object.no_such_file', 'There is no file "' . self::ID . '", or its upload was not finished.'])]
    #[TestWith([true, 2, 'scan', 'object.file_of_another_object', 'The file "' . self::ID . '" belongs to another object.'])]
    #[TestWith([true, 2, 'photo', 'object.file_of_another_object', 'The file "' . self::ID . '" belongs to another object.'])]
    #[TestWith([true, null, 'photo', 'object.file_of_another_field', 'The file "' . self::ID . '" was uploaded for the field "scan".'])]
    #[TestWith([true, 1, 'photo', 'object.file_of_another_field', 'The file "' . self::ID . '" was uploaded for the field "scan".'])]
    public function testAnObjectCannotHaveEveryFile(bool $stored, ?int $owner, string $field, string $finding, string $message): void
    {
        // GIVEN
        $file = self::file();

        if ($stored) {
            $file->complete();
        }

        if ($owner !== null) {
            $file->giveTo(self::object($owner), new FieldPath('scan'));
        }

        try {
            // WHEN
            $file->giveTo(self::object(1), new FieldPath($field));
            self::fail('The object got the file.');
        } catch (FileNotAvailable $refusal) {
            // THEN
            self::assertSame([$finding, $message], [$refusal->finding, $refusal->getMessage()]);
            self::assertSame($owner === null ? null : self::object($owner)->value, $file->object?->value);
        }
    }

    public function testAFileNoObjectNamedInTimeIsRemoved(): void
    {
        // GIVEN
        $file = self::file();
        $file->complete();
        $now = new \DateTimeImmutable('2027-01-01');

        // WHEN
        $removed = array_map(static fn(string $before): bool => $file->abandon(new \DateTimeImmutable($before), $now), ['2026-12-30', '2026-12-30 00:00:01', '2026-12-31']);

        // THEN
        self::assertSame([false, true, false], $removed);
        self::assertTrue($file->isRemoved());
        self::assertFalse($file->isStored());
        self::assertSame($now, $file->removed);
    }

    public function testItsBytesStayWhileAnUploadCanStillBeOnItsWay(): void
    {
        // GIVEN
        $file = self::file();
        $late = new \DateTimeImmutable('2027-01-01');
        $before = $file->canBePurged($late);
        $file->abandon($late, $late);

        // THEN
        self::assertFalse($before);
        self::assertFalse($file->canBePurged(new \DateTimeImmutable('2026-12-30 02:00:00')));
        self::assertTrue($file->canBePurged(new \DateTimeImmutable('2026-12-30 02:00:01')));
    }

    public function testAFileOfAnObjectIsNotAbandoned(): void
    {
        // GIVEN
        $file = self::file();
        $file->complete();
        $file->giveTo(self::object(1), new FieldPath('scan'));

        // THEN
        self::assertFalse($file->abandon(new \DateTimeImmutable('2027-01-01'), new \DateTimeImmutable('2027-01-01')));
        self::assertTrue($file->isStored());
        self::assertNull($file->removed);
    }

    public function testStoredFilesAreGivenOneByOne(): void
    {
        // GIVEN
        $file = self::file();
        $files = new StoredFiles($file);

        // THEN
        self::assertSame([$file], iterator_to_array($files));
        self::assertCount(1, $files);
    }

    /** @param \Closure(StoredFile): mixed $use */
    #[DataProvider('uses')]
    public function testNobodyCanUseAFileThatIsRemoved(\Closure $use, string $message): void
    {
        // GIVEN
        $file = self::file();
        $file->abandon(new \DateTimeImmutable('2027-01-01'), new \DateTimeImmutable('2027-01-01'));

        // THEN
        $this->expectExceptionMessage($message);

        // WHEN
        $use($file);
    }

    /** @param \Closure(StoredFile): mixed $use */
    #[DataProvider('uses')]
    public function testNobodyCanUseAFileWhoseFieldWent(\Closure $use, string $message): void
    {
        // GIVEN
        $new = self::file();
        $file = new StoredFile($new->id, $new->field, $new->facts, $new->uploaded, FileState::Left, null, new \DateTimeImmutable('2026-12-31'));

        // THEN
        $this->expectExceptionMessage($message);

        // WHEN
        $use($file);
    }

    /** @return iterable<string, array{\Closure(StoredFile): mixed, string}> */
    public static function uses(): iterable
    {
        yield 'uploading it again' => [static fn(StoredFile $file) => $file->uploadAgain(new FieldPath('scan'), self::facts(), self::authorship('2027-01-01')), 'The file "' . self::ID . '" was removed.'];
        yield 'the end of an upload' => [static fn(StoredFile $file) => $file->complete(), 'The file "' . self::ID . '" was removed.'];
        yield 'naming it' => [static fn(StoredFile $file): bool => $file->giveTo(self::object(1), new FieldPath('scan')), 'There is no file "' . self::ID . '"'];
    }

    private static function object(int $number): ObjectId
    {
        return new ObjectId(\sprintf('0195c1a2-7b3e-7f10-9c44-%012d', $number));
    }

    private static function file(): StoredFile
    {
        return StoredFile::upload(new FileId(self::ID), new FieldPath('scan'), self::facts(), self::authorship('2026-12-30'));
    }

    private static function authorship(string $day): Authorship
    {
        return new Authorship(new CallerIdentity('anna'), new \DateTimeImmutable($day));
    }

    private static function facts(string $name = 'a.pdf', string $mediaType = 'application/pdf', int $size = 3, string $digit = 'a'): FileFacts
    {
        return new FileFacts(new FileName($name), new MediaType($mediaType), new FileSize($size), new FileHash(str_repeat($digit, 64)));
    }
}
