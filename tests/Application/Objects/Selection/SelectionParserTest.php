<?php

declare(strict_types=1);

namespace App\Tests\Application\Objects\Selection;

use App\Application\Access\Exception\TypeNotReadable;
use App\Application\Access\VisibleType;
use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\QueryFinding;
use App\Application\Objects\Selection\SelectedFields;
use App\Application\Objects\Selection\Selection;
use App\Domain\Files\FileFacts;
use App\Domain\Files\FileHash;
use App\Domain\Files\FileName;
use App\Domain\Files\FileSize;
use App\Domain\Types\Field\MediaType;
use App\Domain\Types\TypeName;
use App\Tests\Application\Access\Readers;
use App\Tests\Application\Objects\SelectionTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class SelectionParserTest extends SelectionTestCase
{
    #[DataProvider('selections')]
    public function testItSaysWhatToShow(string $select, string $expected, string $type = 'order'): void
    {
        self::assertSame($expected, self::text($this->parser()->parse(self::reader(), $select, VisibleType::everything($this->type($type)))));
    }

    /** @return iterable<string, array{0: string, 1: string, 2?: string}> */
    public static function selections(): iterable
    {
        yield 'nothing asked for' => ['', 'order(number,customer,delivery,items,others)'];
        yield 'every field' => ['*', 'order(number,customer,delivery,items,others)'];
        yield 'some fields, in the order they were asked for' => ['others,number', 'order(others,number)'];
        yield 'a reference' => ['customer{name}', 'order(customer:customer(name))'];
        yield 'every field and a reference' => ['*,customer{*}', 'order(number,customer:customer(name,parent),delivery,items,others)'];
        yield 'a reference and every field' => ['customer{name},*', 'order(customer:customer(name),number,delivery,items,others)'];
        yield 'a part of a structure' => ['delivery{note}', 'order(delivery(note))'];
        yield 'a reference in a structure' => ['delivery{*,to{city}}', 'order(delivery(note,to:address(city)))'];
        yield 'a reference in a list' => ['items{name,for{name}},others{parent}', 'order(items(name,for:customer(name)),others:customer(parent))'];
        yield 'what is known about a file' => ['scan{size,name},parts{photo{sha256}},pages{*}', 'paper(scan[size,name],parts(photo[sha256]),pages[name,media_type,size,sha256])', 'paper'];
        yield 'a file as its id' => ['scan', 'paper(scan)', 'paper'];
        yield 'what depends on it' => ['name,address{city}', 'customer(name)+address(city)', 'customer'];
        yield 'only what depends on it' => ['address{customer{name}}', 'customer()+address(customer:customer(name))', 'customer'];
        yield 'as many levels as there can be' => ['customer{parent{parent{name}}}', 'order(customer:customer(parent:customer(parent:customer(name))))'];
        yield 'as many levels in what depends on it' => ['parent{parent{address{city}}}', 'customer(parent:customer(parent:customer()+address(city)))', 'customer'];
    }

    /** @param list<string> $expected */
    #[DataProvider('refused')]
    public function testEverythingWrongIsNamed(string $select, array $expected, string $type = 'order'): void
    {
        try {
            // WHEN
            $this->parser()->parse(self::reader(), $select, VisibleType::everything($this->type($type)));
            self::fail('The selection was accepted.');
        } catch (QueryNotValid $refusal) {
            // THEN
            self::assertSame($expected, array_map(static fn(QueryFinding $finding): string => $finding->parameter . ' ' . $finding->code . ' ' . $finding->message, $refusal->findings));
        }
    }

    /** @return iterable<string, array{0: string, 1: list<string>, 2?: string}> */
    public static function refused(): iterable
    {
        $syntax = static fn(string $message): array => ['select query.not_valid ' . $message];

        yield 'names that are nothing' => ['number, others,x{y},*{*},customer{z},items{q}', [
            'select query.unknown_field The type "customer" has no field "z", and no type of this name depends on it.',
            'select query.unknown_field "items" has no field "q".',
            'select query.unknown_field The type "order" has no field " others", and no type of this name depends on it.',
            'select query.unknown_field The type "order" has no field "x", and no type of this name depends on it.',
            'select query.unknown_field The type "order" has no field "*", and no type of this name depends on it.',
        ]];
        yield 'a type that only points here' => ['order{number}', ['select query.unknown_field The type "customer" has no field "order", and no type of this name depends on it.'], 'customer'];
        yield 'a name used twice' => ['customer{name},customer{parent},items{name,name}', ['select query.not_valid "customer" is named twice.', 'select query.not_valid "name" is named twice.']];
        yield 'something inside a number' => ['number{x}', ['select query.not_valid "number" has nothing inside to select.']];
        yield 'dependent objects without saying what of them' => ['address', ['select query.not_valid Say what to show of the objects of "address", such as "address{*}".'], 'customer'];
        yield 'what nobody knows about a file' => ['scan{id,name{x},size,size,*{y}}', [
            'select query.unknown_field Nothing called "id" is known about the file "scan", only name, media_type, size, sha256.',
            'select query.unknown_field Nothing called "name" is known about the file "scan", only name, media_type, size, sha256.',
            'select query.not_valid "size" is named twice.',
            'select query.unknown_field Nothing called "*" is known about the file "scan", only name, media_type, size, sha256.',
        ], 'paper'];
        yield 'too many levels' => ['customer{parent{parent{parent{name}}}}', ['select query.too_deep A selection goes through at most 4 levels of objects, the first ones included. Those of "customer" are one too many.']];
        yield 'an empty name' => ['number,,others', $syntax('Unexpected "," after 7 characters.')];
        yield 'nothing after a comma' => ['number,', $syntax('The selection ends too early.')];
        yield 'nothing in braces' => ['customer{}', $syntax('Unexpected "}" after 9 characters.')];
        yield 'braces that are not closed' => ['customer{name', $syntax('The selection ends too early.')];
        yield 'braces that were not opened' => ['ą}', $syntax('Unexpected "}" after 1 characters.')];
        yield 'braces after braces' => ['customer{name}{name}', $syntax('Unexpected "{" after 14 characters.')];
        yield 'more characters than a selection has' => [str_repeat('ą', 4001), $syntax('A selection has at most 4000 characters.')];
        yield 'as many characters as a selection has' => [str_repeat('ą', 4000), [\sprintf('select query.unknown_field The type "order" has no field "%s", and no type of this name depends on it.', str_repeat('ą', 4000))]];
    }

    public function testATypeThatDoesNotExistForWhoReadsIsNotOpened(): void
    {
        // GIVEN
        $order = VisibleType::everything($this->type('order'));
        $customer = VisibleType::everything($this->type('customer'));

        // THEN
        // The same request works for whoever sees more, so nothing is said about what is inside the braces.
        self::assertSame('order(customer,others)', self::text($this->parser()->parse(Readers::ofAll('order'), 'customer{name,nothing},others{address{city}}', $order)));

        foreach (['address{city}', 'nothing{city}'] as $select) {
            try {
                // WHEN
                $this->parser()->parse(Readers::ofAll('customer'), $select, $customer);
                self::fail('The selection was accepted.');
            } catch (QueryNotValid $refusal) {
                // THEN
                self::assertSame(\sprintf('The type "customer" has no field "%s", and no type of this name depends on it.', strtok($select, '{')), $refusal->findings[0]->message);
            }
        }
    }

    public function testAMaskedFieldIsSelectedWithoutWhatIsInsideAndAHiddenOneIsUnknown(): void
    {
        // GIVEN
        $order = VisibleType::everything($this->type('order'));
        $reader = Readers::with(['order' => ['fields' => ['delivery' => 'mask', 'items.for' => 'mask']], 'customer' => ['fields' => ['name' => 'hide', 'parent' => 'mask']]]);
        $masked = $this->visible()->find($reader, new TypeName('order'));

        // THEN
        self::assertSame('order(customer:customer(parent))', self::text($this->parser()->parse($reader, 'customer{parent{nothing{deep}}}', $order)));
        self::assertSame('order(delivery,items(for))', self::text($this->parser()->parse($reader, 'delivery{nothing,to{city}},items{for{nothing}}', $masked)));

        $words = [];

        foreach (['name', 'nothing'] as $field) {
            try {
                // WHEN
                $this->parser()->parse($reader, \sprintf('customer{%s}', $field), $order);
                self::fail('The selection was accepted.');
            } catch (QueryNotValid $refusal) {
                // THEN
                self::assertCount(1, $refusal->findings);
                $words[] = [$refusal->findings[0]->parameter, $refusal->findings[0]->code, strtr($refusal->findings[0]->message, ['"' . $field . '"' => '…'])];
            }
        }

        self::assertSame($words[1], $words[0]);
    }

    public function testATypeOfWhichNothingIsShownIsNotOpened(): void
    {
        // THEN
        $this->expectException(TypeNotReadable::class);

        // WHEN
        $this->parser()->parse(Readers::with(['order' => [], 'customer' => ['classifications' => ['pii' => 'show']]]), 'customer{parent}', VisibleType::everything($this->type('order')));
    }

    private static function facts(): FileFacts
    {
        return new FileFacts(new FileName('a.pdf'), new MediaType('application/pdf'), new FileSize(3), new FileHash(str_repeat('a', 64)));
    }

    private static function text(Selection $selection): string
    {
        return $selection->type->definition->name->value . self::fields($selection->fields) . implode('', array_map(static fn(Selection $one): string => '+' . self::text($one), $selection->dependents));
    }

    private static function fields(SelectedFields $fields): string
    {
        $texts = [];

        foreach ($fields as $selected) {
            $texts[] = $selected->field->name->value . ($selected->inside === null ? '' : self::fields($selected->inside)) . ($selected->opened === null ? '' : ':' . self::text($selected->opened))
                . ($selected->facts === null ? '' : '[' . implode(',', array_keys($selected->facts->of(self::facts()))) . ']');
        }

        return '(' . implode(',', $texts) . ')';
    }
}
