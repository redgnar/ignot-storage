<?php

declare(strict_types=1);

namespace App\Tests\Application\Objects;

use App\Application\Access\Reader;
use App\Application\Access\VisibleTypes;
use App\Application\Objects\ObjectDocument;
use App\Application\Objects\Selection\SelectionParser;
use App\Application\Objects\WriteObject;
use App\Application\Types\GetType;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Tests\Application\Access\Readers;
use App\Tests\Application\Files\Fake\InMemoryFiles;
use App\Tests\Application\Objects\Fake\ImmediateTransaction;
use App\Tests\Application\Objects\Fake\InMemoryObjects;
use App\Tests\Application\Types\Fake\InMemoryTypes;
use App\Tests\Domain\Types\DefinitionTestCase;
use Symfony\Component\Clock\MockClock;

/** Orders of customers, whose addresses depend on them. */
abstract class SelectionTestCase extends DefinitionTestCase
{
    protected InMemoryTypes $types;

    protected InMemoryObjects $objects;

    protected InMemoryFiles $files;

    protected function setUp(): void
    {
        $this->types = new InMemoryTypes();
        $this->objects = new InMemoryObjects();
        $this->files = new InMemoryFiles();
        $reference = static fn(string $name, string $to, bool $owner = false): \stdClass => self::field(['name' => $name, 'kind' => 'reference', 'to' => $to, 'on_delete' => $owner ? 'cascade' : 'refuse', 'required' => $owner]);
        $this->defineType('customer', [self::field(['name' => 'name']), $reference('parent', 'customer')]);
        $this->defineType('address', [$reference('customer', 'customer', true), self::field(['name' => 'city'])]);
        $this->defineType('node', [$reference('up', 'node', true)]);
        $this->defineType('order', [
            self::field(['name' => 'number', 'kind' => 'integer']),
            $reference('customer', 'customer'),
            self::field(['name' => 'delivery', 'kind' => 'structure', 'fields' => [self::field(['name' => 'note']), $reference('to', 'address')]]),
            self::field(['name' => 'items', 'kind' => 'list', 'max_items' => 1000, 'of' => ['kind' => 'structure', 'fields' => [self::field(['name' => 'name']), $reference('for', 'customer')]]]),
            self::field(['name' => 'others', 'kind' => 'list', 'max_items' => 1000, 'of' => ['kind' => 'reference', 'to' => 'customer']]),
        ]);
        $this->defineType('link', [self::field(['name' => 'orders', 'kind' => 'list', 'max_items' => 1000, 'of' => ['kind' => 'reference', 'to' => 'order']])]);
        $this->defineType('paper', [
            self::field(['name' => 'scan', 'kind' => 'file']),
            self::field(['name' => 'parts', 'kind' => 'list', 'max_items' => 1000, 'of' => ['kind' => 'structure', 'fields' => [self::field(['name' => 'note']), self::field(['name' => 'photo', 'kind' => 'file'])]]]),
            self::field(['name' => 'pages', 'kind' => 'list', 'max_items' => 1000, 'of' => ['kind' => 'file']]),
        ]);
        $this->defineType('folder', [self::field(['name' => 'papers', 'kind' => 'list', 'max_items' => 1000, 'of' => ['kind' => 'reference', 'to' => 'paper']])]);
    }

    protected function parser(): SelectionParser
    {
        return new SelectionParser($this->visible(), $this->objects);
    }

    protected function visible(): VisibleTypes
    {
        return new VisibleTypes(new GetType($this->types));
    }

    protected static function reader(): Reader
    {
        return Readers::ofAll('customer', 'address', 'node', 'order', 'link', 'paper', 'folder');
    }

    protected function type(string $name): Type
    {
        return new GetType($this->types)(new TypeName($name));
    }

    protected function write(string $type, int $number, string $json): void
    {
        new WriteObject(new GetType($this->types), new ImmediateTransaction(), $this->objects, $this->objects->saving($this->files), new MockClock('2026-12-30 10:00:00'))(new TypeName($type), new ObjectId(self::id($number)), new ObjectDocument(self::ids($json)), new CallerIdentity('anna'));
    }

    protected static function id(int $number): string
    {
        return \sprintf('0195c1a2-7b3e-7f10-9c44-%012d', $number);
    }

    /** @param string $json with a number in quotes for each id */
    protected static function ids(string $json): string
    {
        return (string) preg_replace_callback('~"(\d+)"~', static fn(array $match): string => '"' . self::id((int) $match[1]) . '"', $json);
    }

    /** @param list<\stdClass> $fields */
    private function defineType(string $name, array $fields): void
    {
        $type = Type::define($this->types->nextId(), new TypeDefinitionParser()->parse(self::document(['name' => $name, 'fields' => $fields])), new \DateTimeImmutable());
        $type->activate();
        $this->types->save($type);
        $this->objects->know($type);
    }
}
