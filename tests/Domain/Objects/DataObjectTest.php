<?php

declare(strict_types=1);

namespace App\Tests\Domain\Objects;

use App\Domain\Objects\Authorship;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\DataObject;
use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectId;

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
    }

    public function testAChangeIsTheNextRevisionAndKeepsWhoCreated(): void
    {
        // GIVEN
        $object = self::object(self::content('{"integer": 1}'), $created = self::by('anna'));
        $content = self::content('{"integer": 2}');

        // WHEN
        $changed = $object->change($content, $by = self::by('jan'));

        // THEN
        self::assertTrue($changed);
        self::assertSame(2, $object->revision->value);
        self::assertSame([$content, $created, $by], [$object->content, $object->created, $object->changed]);
    }

    public function testTheSameContentChangesNothing(): void
    {
        // GIVEN
        $object = self::object(self::content('{"integer": 1}'), $created = self::by('anna'));

        // WHEN
        $changed = $object->change(self::content('{"integer": 1, "text": null}'), self::by('jan'));

        // THEN
        self::assertFalse($changed);
        self::assertSame(1, $object->revision->value);
        self::assertSame($created, $object->changed);
    }

    private static function object(ObjectContent $content, Authorship $authorship): DataObject
    {
        return DataObject::create(new ObjectId('0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11'), $content, $authorship);
    }

    private static function by(string $caller): Authorship
    {
        return new Authorship(new CallerIdentity($caller), new \DateTimeImmutable('2026-12-29T12:00:00Z'));
    }
}
