<?php

declare(strict_types=1);

namespace App\Tests\Domain\Objects;

use App\Domain\Objects\Authorship;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\DataObject;
use App\Domain\Objects\Event\ObjectChanged;
use App\Domain\Objects\Event\ObjectCreated;
use App\Domain\Objects\Event\ObjectEvent;
use App\Domain\Objects\Event\ObjectRestored;
use App\Domain\Objects\Event\RevisionKept;
use App\Domain\Objects\Exception\UnexpectedRevision;
use App\Domain\Objects\ExpectedRevision;
use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectRevision;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Field\FieldNames;

final class DataObjectTest extends ObjectsTestCase
{
    public function testANewObjectStartsWithItsFirstRevision(): void
    {
        // GIVEN
        $content = self::content('{"integer": 1}');
        $authorship = self::by('anna');

        // WHEN
        $object = self::object($content, $authorship);

        // THEN
        self::assertSame(1, $object->revision->value);
        self::assertSame([$content, $authorship, $authorship], [$object->content, $object->created, $object->changed]);
        self::assertEquals([new ObjectCreated($authorship, self::names('integer'))], self::events($object));
    }

    public function testAChangeIsTheNextRevisionAndKeepsWhoCreated(): void
    {
        // GIVEN
        $object = self::found(self::content('{"integer": 1}'), $created = self::by('anna'));
        $content = self::content('{"integer": 2}');

        // WHEN
        $object->change($content, $by = self::by('jan'), false);

        // THEN
        self::assertSame(2, $object->revision->value);
        self::assertSame([$content, $created, $by], [$object->content, $object->created, $object->changed]);
        self::assertEquals([new ObjectChanged($by, self::names('integer'))], self::events($object));
        self::assertSame([], self::events($object));
    }

    public function testTheSameContentChangesNothing(): void
    {
        // GIVEN
        $object = self::found(self::content('{"integer": 1}'), $created = self::by('anna'));

        // WHEN
        $object->change(self::content('{"integer": 1, "text": null}'), self::by('jan'), false);

        // THEN
        self::assertSame(1, $object->revision->value);
        self::assertSame($created, $object->changed);
        self::assertSame([], self::events($object));
    }

    public function testANewObjectCanBeKeptAsARevision(): void
    {
        // WHEN
        $object = self::object($content = self::content('{"integer": 1}'), $by = self::by('anna'), keepRevision: true);

        // THEN
        self::assertTrue($object->revisionKept);
        self::assertEquals(
            [new ObjectCreated($by, self::names('integer')), new RevisionKept(new ObjectRevision(new RevisionNumber(1), $content, $by))],
            self::events($object),
        );
    }

    public function testAChangeOfAKeptStateIsKeptOnlyWhenAsked(): void
    {
        // GIVEN
        $object = self::found(self::content('{"integer": 1}'), self::by('anna'), revisionKept: true);

        // WHEN
        $object->change(self::content('{"integer": 2}'), $jan = self::by('jan'), false);
        $keptAfterTheFirst = $object->revisionKept;
        $object->change($last = self::content('{"integer": 3}'), $ewa = self::by('ewa'), true);

        // THEN
        self::assertFalse($keptAfterTheFirst);
        self::assertTrue($object->revisionKept);
        self::assertEquals(
            [new ObjectChanged($jan, self::names('integer')), new ObjectChanged($ewa, self::names('integer')), new RevisionKept(new ObjectRevision(new RevisionNumber(3), $last, $ewa))],
            self::events($object),
        );
    }

    public function testAStateIsKeptOnceAndStaysWithWhoMadeIt(): void
    {
        // GIVEN
        $object = self::found($content = self::content('{"integer": 1}'), $by = self::by('anna'));

        // WHEN
        $object->change(self::content('{"integer": 1}'), self::by('jan'), true);
        $object->change(self::content('{"integer": 1}'), self::by('jan'), true);

        // THEN
        self::assertEquals([new RevisionKept(new ObjectRevision(new RevisionNumber(1), $content, $by))], self::events($object));
    }

    public function testAChangeOfAnotherRevisionThanExpectedIsRefused(): void
    {
        // GIVEN
        $object = self::found($content = self::content('{"integer": 1}'), self::by('anna'));

        try {
            // WHEN
            $object->change(self::content('{"integer": 2}'), self::by('jan'), true, new ExpectedRevision(2));
            self::fail('The change was accepted.');
        } catch (UnexpectedRevision $refusal) {
            // THEN
            self::assertSame('Revision 2 was expected, and the object is at revision 1.', $refusal->getMessage());
        }

        self::assertSame([$content, []], [$object->content, self::events($object)]);
        $object->change(self::content('{"integer": 2}'), self::by('jan'), false, new ExpectedRevision(1));
        self::assertSame(2, $object->revision->value);
    }

    public function testContentThatIsAlreadyThereIsNoSurprise(): void
    {
        // GIVEN
        $object = self::found(self::content('{"integer": 1}'), self::by('anna'));

        // WHEN
        $object->change(self::content('{"integer": 1}'), self::by('jan'), false, new ExpectedRevision(7));
        $object->restore(self::revision(5, '{"integer": 1}'), self::by('jan'), new ExpectedRevision(7));

        // THEN
        self::assertSame(1, $object->revision->value);
    }

    public function testRestoringKeepsTheStateItReplacesAndTheOneItMakes(): void
    {
        // GIVEN
        $object = self::found($replaced = self::content('{"integer": 1}'), $anna = self::by('anna'));
        $revision = self::revision(5, '{"integer": 2}');

        // WHEN
        $object->restore($revision, $jan = self::by('jan'), new ExpectedRevision(1));

        // THEN
        self::assertSame([2, $revision->content, $jan], [$object->revision->value, $object->content, $object->changed]);
        self::assertTrue($object->revisionKept);
        self::assertEquals([
            new RevisionKept(new ObjectRevision(new RevisionNumber(1), $replaced, $anna)),
            new ObjectRestored($jan, self::names('integer')),
            new RevisionKept(new ObjectRevision(new RevisionNumber(2), $revision->content, $jan, new RevisionNumber(5))),
        ], self::events($object));
    }

    public function testRestoringWhatTheObjectHoldsOnlyKeepsIt(): void
    {
        // GIVEN
        $object = self::found($content = self::content('{"integer": 1}'), $by = self::by('anna'));

        // WHEN
        $object->restore(self::revision(5, '{"integer": 1}'), self::by('jan'));

        // THEN
        self::assertEquals([new RevisionKept(new ObjectRevision(new RevisionNumber(1), $content, $by))], self::events($object));
    }

    public function testARestoreCanExpectNothing(): void
    {
        // GIVEN
        $object = self::found(self::content('{"integer": 1}'), self::by('anna'), revisionKept: true);

        // WHEN
        $object->restore(self::revision(5, '{"integer": 2}'), self::by('jan'));

        // THEN
        self::assertSame(2, $object->revision->value);
        self::assertCount(2, self::events($object));
    }

    public function testARestoreOfAnotherRevisionThanExpectedIsRefused(): void
    {
        // GIVEN
        $object = self::found(self::content('{"integer": 1}'), self::by('anna'));

        try {
            // WHEN
            $object->restore(self::revision(5, '{"integer": 2}'), self::by('jan'), new ExpectedRevision(2));
            self::fail('The restore was accepted.');
        } catch (UnexpectedRevision) {
            // THEN
            self::assertSame([], self::events($object));
        }
    }

    private static function names(string ...$names): FieldNames
    {
        return new FieldNames(...array_map(static fn(string $name): FieldName => new FieldName($name), $names));
    }

    private static function revision(int $number, string $json): ObjectRevision
    {
        return new ObjectRevision(new RevisionNumber($number), self::content($json), self::by('ewa'));
    }

    private static function object(ObjectContent $content, Authorship $authorship, bool $keepRevision = false): DataObject
    {
        return DataObject::create(new ObjectId('0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11'), $content, $authorship, $keepRevision);
    }

    private static function found(ObjectContent $content, Authorship $authorship, bool $revisionKept = false): DataObject
    {
        return new DataObject(new ObjectId('0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11'), new RevisionNumber(1), $content, $authorship, $authorship, $revisionKept);
    }

    /** @return list<ObjectEvent> */
    private static function events(DataObject $object): array
    {
        return iterator_to_array($object->releaseEvents(), false);
    }

    private static function by(string $caller): Authorship
    {
        return new Authorship(new CallerIdentity($caller), new \DateTimeImmutable('2026-12-29T12:00:00Z'));
    }
}
