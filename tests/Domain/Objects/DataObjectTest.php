<?php

declare(strict_types=1);

namespace App\Tests\Domain\Objects;

use App\Domain\Objects\Authorship;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\DataObject;
use App\Domain\Objects\Event\ObjectChanged;
use App\Domain\Objects\Event\ObjectCreated;
use App\Domain\Objects\Event\ObjectDeleted;
use App\Domain\Objects\Event\ObjectErased;
use App\Domain\Objects\Event\ObjectEvent;
use App\Domain\Objects\Event\ObjectRestored;
use App\Domain\Objects\Exception\ObjectIsDeleted;
use App\Domain\Objects\Exception\RevisionWithoutContent;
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
        $object->change($content, $by = self::by('jan'));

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
        $object->change(self::content('{"integer": 1, "text": null}'), self::by('jan'));

        // THEN
        self::assertSame(1, $object->revision->value);
        self::assertSame($created, $object->changed);
        self::assertSame([], self::events($object));
    }

    public function testAChangeOfAnotherRevisionThanExpectedIsRefused(): void
    {
        // GIVEN
        $object = self::found($content = self::content('{"integer": 1}'), self::by('anna'));

        try {
            // WHEN
            $object->change(self::content('{"integer": 2}'), self::by('jan'), new ExpectedRevision(2));
            self::fail('The change was accepted.');
        } catch (UnexpectedRevision $refusal) {
            // THEN
            self::assertSame('Revision 2 was expected, and the object is at revision 1.', $refusal->getMessage());
        }

        self::assertSame([$content, []], [$object->content, self::events($object)]);
        $object->change(self::content('{"integer": 2}'), self::by('jan'), new ExpectedRevision(1));
        self::assertSame(2, $object->revision->value);
    }

    public function testContentThatIsAlreadyThereIsNoSurprise(): void
    {
        // GIVEN
        $object = self::found(self::content('{"integer": 1}'), self::by('anna'));

        // WHEN
        $object->change(self::content('{"integer": 1}'), self::by('jan'), new ExpectedRevision(7));
        $object->restore(self::revision(5, '{"integer": 1}'), self::by('jan'), new ExpectedRevision(7));

        // THEN
        self::assertSame(1, $object->revision->value);
        self::assertSame([], self::events($object));
    }

    public function testARestoreIsAChangeToTheContentOfTheRevision(): void
    {
        // GIVEN
        $object = self::found(self::content('{"integer": 1}'), self::by('anna'));
        $revision = self::revision(5, '{"integer": 2}');

        // WHEN
        $object->restore($revision, $jan = self::by('jan'), new ExpectedRevision(1));

        // THEN
        self::assertSame([2, $revision->content, $jan], [$object->revision->value, $object->content, $object->changed]);
        self::assertEquals([new ObjectRestored($jan, self::names('integer'), new RevisionNumber(5))], self::events($object));
    }

    public function testARestoreCanExpectNothing(): void
    {
        // GIVEN
        $object = self::found(self::content('{"integer": 1}'), self::by('anna'));

        // WHEN
        $object->restore(self::revision(5, '{"integer": 2}'), self::by('jan'));

        // THEN
        self::assertSame(2, $object->revision->value);
        self::assertCount(1, self::events($object));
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

    public function testADeletionIsAChangeThatLeavesNoContent(): void
    {
        // GIVEN
        $object = self::found(self::content('{"integer": 1, "text": "a"}'), $created = self::by('anna'));

        // WHEN
        $object->delete($jan = self::by('jan'), new ExpectedRevision(1));

        // THEN
        self::assertSame([2, null, $created, $jan, false], [$object->revision->value, $object->content, $object->created, $object->changed, $object->erased]);
        self::assertEquals([new ObjectDeleted($jan, self::names('text', 'integer'))], self::events($object));
    }

    public function testADeletedObjectIsNotDeletedAgain(): void
    {
        // GIVEN
        $object = self::deleted();

        // WHEN
        $object->delete(self::by('ewa'), new ExpectedRevision(7));

        // THEN
        self::assertSame([2, 'jan', []], [$object->revision->value, $object->changed->by->value, self::events($object)]);
    }

    public function testADeletedObjectIsNotWritten(): void
    {
        // GIVEN
        $object = self::deleted();

        // THEN
        $this->expectException(ObjectIsDeleted::class);

        // WHEN
        $object->change(self::content('{"integer": 1}'), self::by('ewa'));
    }

    public function testARestoreBringsADeletedObjectBack(): void
    {
        // GIVEN
        $object = self::deleted();

        // WHEN
        $object->restore(self::revision(1, '{"integer": 1}'), $ewa = self::by('ewa'), new ExpectedRevision(2));

        // THEN
        self::assertSame([3, '{"integer":1}'], [$object->revision->value, $object->content?->toJson()]);
        self::assertEquals([new ObjectRestored($ewa, self::names('integer'), new RevisionNumber(1), true)], self::events($object));
    }

    public function testAWriteThatMayRestoreBringsADeletedObjectBack(): void
    {
        // GIVEN
        $object = self::deleted();

        // WHEN
        $object->change(self::content('{"integer": 7}'), $ewa = self::by('ewa'), new ExpectedRevision(2), restore: true);

        // THEN
        self::assertSame([3, '{"integer":7}'], [$object->revision->value, $object->content?->toJson()]);
        self::assertEquals([new ObjectRestored($ewa, self::names('integer'), null, true)], self::events($object));
        self::assertFalse($object->isNew());

        // WHEN
        $object->change(self::content('{"integer": 8}'), $ewa, restore: true);

        // THEN
        self::assertEquals([new ObjectChanged($ewa, self::names('integer'))], self::events($object));
    }

    public function testAWriteThatMayRestoreCanExpectNothing(): void
    {
        // GIVEN
        $object = self::deleted();

        // WHEN
        $object->change(self::content('{"integer": 7}'), self::by('ewa'), restore: true);

        // THEN
        self::assertSame(3, $object->revision->value);
    }

    public function testAWriteThatMayRestoreExpectsTheRevisionOfTheDeletion(): void
    {
        // THEN
        $this->expectException(UnexpectedRevision::class);

        // WHEN
        self::deleted()->change(self::content('{"integer": 7}'), self::by('ewa'), new ExpectedRevision(1), restore: true);
    }

    public function testNoWriteBringsAnErasedObjectBack(): void
    {
        // GIVEN
        $object = self::deleted();
        $object->erase(self::by('jan'));

        // THEN
        $this->expectException(ObjectIsDeleted::class);

        // WHEN
        $object->change(self::content('{"integer": 7}'), self::by('ewa'), restore: true);
    }

    public function testARevisionWithoutContentIsNotRestored(): void
    {
        // GIVEN
        $object = self::deleted();

        // THEN
        $this->expectException(RevisionWithoutContent::class);

        // WHEN
        $object->restore(new ObjectRevision(new RevisionNumber(2), null, self::by('jan')), self::by('ewa'));
    }

    public function testAnErasureDeletesForGood(): void
    {
        // GIVEN
        $object = self::found(self::content('{"integer": 1}'), self::by('anna'));

        // WHEN
        $object->erase($jan = self::by('jan'), new ExpectedRevision(1));

        // THEN
        self::assertSame([2, null, true], [$object->revision->value, $object->content, $object->erased]);
        self::assertEquals([new ObjectErased($jan, self::names('integer'))], self::events($object));
        $object->erase(self::by('ewa'), new ExpectedRevision(7));
        $object->delete(self::by('ewa'));
        self::assertSame([2, []], [$object->revision->value, self::events($object)]);
    }

    public function testAnObjectDeletedBeforeCanStillBeErased(): void
    {
        // GIVEN
        $object = self::deleted();

        // WHEN
        $object->erase($ewa = self::by('ewa'));

        // THEN
        self::assertSame([3, $ewa, true], [$object->revision->value, $object->changed, $object->erased]);
        self::assertEquals([new ObjectErased($ewa, self::names())], self::events($object));
    }

    public function testNeitherIsDoneToAnotherRevisionThanExpected(): void
    {
        // GIVEN
        $object = self::found($content = self::content('{"integer": 1}'), self::by('anna'));
        $refused = 0;

        // WHEN
        foreach ([$object->delete(...), $object->erase(...)] as $remove) {
            try {
                $remove(self::by('jan'), new ExpectedRevision(2));
            } catch (UnexpectedRevision) {
                ++$refused;
            }
        }

        // THEN
        self::assertSame([2, 1, $content, false, []], [$refused, $object->revision->value, $object->content, $object->erased, self::events($object)]);
    }

    private static function deleted(): DataObject
    {
        return new DataObject(new ObjectId('0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11'), new RevisionNumber(2), null, self::by('anna'), self::by('jan'));
    }

    private static function names(string ...$names): FieldNames
    {
        return new FieldNames(...array_map(static fn(string $name): FieldName => new FieldName($name), $names));
    }

    private static function revision(int $number, string $json): ObjectRevision
    {
        return new ObjectRevision(new RevisionNumber($number), self::content($json), self::by('ewa'));
    }

    private static function object(ObjectContent $content, Authorship $authorship): DataObject
    {
        return DataObject::create(new ObjectId('0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11'), $content, $authorship);
    }

    private static function found(ObjectContent $content, Authorship $authorship): DataObject
    {
        return new DataObject(new ObjectId('0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11'), new RevisionNumber(1), $content, $authorship, $authorship);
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
