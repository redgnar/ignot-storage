<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Tests\StoredAccess;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A field of every kind that is hidden or masked, on every way of reading. The type "paper" has them, and "other" is the
 * same without them, so whatever tells the two apart says something about a hidden field.
 *
 * @phpstan-type Answer array{headers: array<mixed>, status: int, body: string}
 */
final class FieldsTest extends ObjectsConformanceTestCase
{
    /** What an object has in them, by the kind, and what is shown of it behind a mask. */
    private const array KINDS = [
        'text' => ['Zanzibar-4711-żółć', '…żółć', ['max_length' => 30, 'filterable' => true, 'searchable' => true]],
        'integer' => [778899112, null, ['filterable' => true]],
        'decimal' => [556677.25, null, ['precision' => 9, 'scale' => 2, 'filterable' => true]],
        'date' => ['1971-08-23', '1971', ['filterable' => true]],
        'datetime' => ['1983-07-19T04:05:06Z', null, ['filterable' => true]],
        'boolean' => [true, null, ['filterable' => true]],
        'choice' => ['confidential', null, ['options' => ['confidential', 'open'], 'filterable' => true]],
        'external_address' => ['https://hidden.example/path', null, []],
        'reference' => [self::UNIT, null, ['to' => 'unit', 'filterable' => true]],
        'file' => [self::FILE, null, []],
    ];

    /** Parts of those values that no answer may have. */
    private const array NEEDLES = ['Zanzibar', '4711', '778899112', '556677', '1971-08', '08-23', '1983', '04:05', 'confidential', 'hidden.example', self::UNIT, self::FILE, 'plan.pdf', self::HASH];

    private const string UNIT = '0195c1a2-7b3e-7f10-9c44-000000000777';

    private const string FILE = '0195c1a2-7b3e-7f10-9c44-000000000888';

    /** Of the bytes of the file. */
    private const string HASH = 'cdd702062b9213be3d8c96f27928ac70c549a2bf7e5e1a130aa514fc3a0ff30e';

    private const array SHOW = ['public' => 'show'];

    /** @param bool $filtered whether the profile has a filter with a field that is not shown */
    #[DataProvider('hidden')]
    public function testATypeWithAHiddenFieldIsLikeOneWithoutIt(string $place, bool $filtered): void
    {
        // GIVEN
        $this->plant($place);
        $token = $this->readerOf($place, 'hide', $filtered);
        $everything = $this->readerOf($place, 'show', false);

        foreach ([...self::reads(), ...($filtered ? self::comparisons($place) : self::requests($place)), ...$this->cursors($place, $everything)] as $path) {
            // WHEN
            $paper = $this->ask($token, $path);

            // THEN
            self::assertSame($this->ask($token, strtr($path, ['paper' => 'other'])), self::other($paper), $path);
            self::assertNothingIsIn($paper, $path);
        }

        foreach (self::reads() as $path) {
            self::assertStringNotContainsString('secret', json_encode($this->ask($token, $path), \JSON_THROW_ON_ERROR), $path);
        }

        $this->assertNothingPointsAtTheUnit($token);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function hidden(): iterable
    {
        foreach (['object', 'structure', 'entry', 'list', 'whole'] as $place) {
            yield $place => [$place, false];
            yield $place . ', with a filter that uses one' => [$place, true];
        }
    }

    #[DataProvider('hidden')]
    public function testOfAMaskedFieldNothingButItsPartIsSeen(string $place, bool $filtered): void
    {
        // GIVEN
        $this->plant($place);
        $token = $this->readerOf($place, 'mask', $filtered);
        $everything = $this->readerOf($place, 'show', false);

        // WHEN
        foreach ([...self::reads(), ...($filtered ? [] : self::requests($place))] as $path) {
            // THEN
            self::assertNothingIsIn($this->ask($token, $path), $path);
        }

        // It is an unknown field for whoever wants to compare it.
        foreach ([...self::comparisons($place), ...$this->cursors($place, $everything), '/files/paper/' . self::FILE] as $path) {
            $paper = $this->ask($token, $path);
            self::assertContains($paper['status'], [400, 404], $path);
            self::assertSame($this->ask($token, strtr($path, ['paper' => 'other'])), self::other($paper), $path);
        }

        $this->assertNothingPointsAtTheUnit($token);
        $object = $this->document($token, '/objects/paper/' . self::id(1));
        self::assertSame(self::masked($place), [$object['content'], $object['masked']]);
        $all = array_map(static fn(string $pointer): string => '/to_paper' . $pointer, self::masked($place)[1]);

        foreach (['/objects/paper/' . self::id(1) . '/revisions/2' => $object['masked'], '/objects/holder/' . self::id(1) . '?select=to_paper{*}' => $all] as $path => $masked) {
            $read = $this->document($token, $path);
            self::assertSame($masked, $read['masked'], $path);
            self::assertIsArray($read['content']);
            self::assertEquals($object['content'], isset($read['content']['to_paper']) && \is_array($read['content']['to_paper']) ? array_diff_key($read['content']['to_paper'], ['id' => true]) : $read['content']);
        }

        $definition = $this->ask($token, '/types/paper')['body'];
        self::assertStringContainsString('"masked":true', $definition);
        // As many as without the masked fields.
        self::assertSame(substr_count($this->ask($token, '/types/other')['body'], '"filterable":true'), substr_count($definition, '"filterable":true'));
        self::assertStringNotContainsString('"searchable":true', $definition);
        self::assertArrayNotHasKey('masked', $this->document($token, '/objects/paper/' . self::id(2)));
        self::assertArrayNotHasKey('masked', $this->document($token, '/objects/paper/' . self::id(1) . '?select=number'));
    }

    /** The limit of what one answer holds would say that they are there. */
    public function testEntriesOfHiddenValuesAloneDoNotCount(): void
    {
        // GIVEN
        $shown = array_map(static fn(int $number): array => self::field('part_' . $number, ['kind' => 'integer']), range(1, 10));
        $secret = self::field('secret_text', ['kind' => 'integer'], 'secret');

        foreach (['paper' => [...$shown, $secret], 'other' => $shown] as $type => $fields) {
            $this->define($type, [self::field('parts', ['kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => $fields]])]);
        }

        $this->define('holder', array_map(static fn(string $name): array => self::field('to_' . $name, ['kind' => 'reference', 'to' => $name]), ['paper', 'other']));

        foreach (range(1, 11) as $number) {
            $this->write($this->connection, 'paper', $number, json_encode(['parts' => array_fill(0, 1000, ['secret_text' => 1])], \JSON_THROW_ON_ERROR));
            $this->write($this->connection, 'other', $number, '{}');
            $this->write($this->connection, 'holder', $number, \sprintf('{"to_paper": "%1$s", "to_other": "%1$s"}', self::id($number)));
        }

        $rule = ['classifications' => self::SHOW];
        $token = StoredAccess::in(self::getContainer())->token('reader', ['paper' => $rule, 'other' => $rule, 'holder' => $rule]);

        foreach (['/objects/paper?limit=11', '/objects/holder?limit=11&select=to_paper{*}'] as $path) {
            // WHEN
            $paper = $this->ask($token, $path);

            // THEN
            self::assertSame(200, $paper['status'], $paper['body']);
            self::assertSame($this->ask($token, strtr($path, ['paper' => 'other'])), self::other($paper));
        }
    }

    /** The current state is masked by the database, and a revision where it is read. */
    public function testTheDatabaseAndTheStoreMaskAlike(): void
    {
        // GIVEN
        $note = ['name' => 'note', 'kind' => 'text', 'classification' => 'secret', 'description' => 'A field.'];
        $day = ['name' => 'day', 'kind' => 'date', 'classification' => 'secret', 'description' => 'A field.'];
        $this->define('paper', [$note, $day, ['name' => 'seat', 'kind' => 'structure', 'fields' => [$note]], ['name' => 'parts', 'kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => [$note]]]], versioned: true);
        $texts = [
            '' => null, 'a' => null, '1234567' => null, 'żółwżół' => null, '       ' => null, "\u{1F600}\u{1F600}\u{1F600}\u{1F600}" => null,
            '12345678' => '…5678', 'abcdefgh ' => '…fgh ', '        ' => '…    ', 'żółwżółw' => '…żółw', "1234567\u{1F600}" => "…567\u{1F600}", "1234567e\u{301}" => "…67e\u{301}", "12345\n78" => "…5\n78", 'abcd%_\\\'' => '…%_\\\'',
        ];
        $days = ['0001-01-01' => '0001', '1980-02-29' => '1980', '9999-12-31' => '9999'];
        $token = StoredAccess::in(self::getContainer())->token('reader', ['paper' => ['classifications' => self::SHOW + ['secret' => 'mask']]]);
        $number = 0;

        foreach ($texts as $text => $part) {
            $text = (string) $text;
            $day = array_keys($days)[$number % 3];
            $written = json_encode(['note' => $text, 'day' => $day, 'seat' => ['note' => $text], 'parts' => [['note' => $text]]], \JSON_THROW_ON_ERROR);
            $this->write($this->connection, 'paper', ++$number, $written);

            // WHEN
            $object = $this->document($token, '/objects/paper/' . self::id($number));
            $revision = $this->document($token, '/objects/paper/' . self::id($number) . '/revisions/1');

            // THEN
            self::assertSame(['note' => $part, 'day' => $days[$day], 'seat' => ['note' => $part], 'parts' => [['note' => $part]]], $object['content']);
            self::assertSame(['/note', '/day', '/seat/note', '/parts/0/note'], $object['masked']);
            self::assertSame([$object['content'], $object['masked']], [$revision['content'], $revision['masked']]);
        }
    }

    /** A value that is not there is no secret of a masked field: that there is one is what a mask says. */
    #[TestWith(['object'])]
    #[TestWith(['structure'])]
    #[TestWith(['entry'])]
    #[TestWith(['list'])]
    #[TestWith(['whole'])]
    public function testAMissingValueIsMissing(string $place): void
    {
        // GIVEN
        $this->plant($place);

        // WHEN
        $masked = $this->document($this->readerOf($place, 'mask', false), '/objects/paper/' . self::id(2));
        $shown = $this->document($this->readerOf($place, 'show', false), '/objects/paper/' . self::id(2));

        // THEN
        self::assertArrayNotHasKey('masked', $masked);
        self::assertSame($shown['content'], $masked['content']);
    }

    /**
     * That something changed is said by the number of the revision already.
     *
     * @param list<list<string>> $expected
     */
    #[TestWith(['object', 'hide', [['number'], [], ['number']]])]
    #[TestWith(['object', 'mask', [['number'], ['secret_text'], ['number', 'secret_text']]])]
    #[TestWith(['structure', 'hide', [['number'], ['seat'], ['number', 'seat']]])]
    #[TestWith(['whole', 'hide', [['number'], [], ['number']]])]
    public function testAnEntryOfTheAuditNamesTheFieldsThatAreSeen(string $place, string $visibility, array $expected): void
    {
        // GIVEN
        $this->plant($place, false);

        foreach ([[1, 'a'], [1, 'b'], [2, 'b']] as [$number, $text]) {
            $secret = ['secret_text' => $text];
            $this->write($this->connection, 'paper', 5, json_encode(['number' => $number] + match ($place) {
                'structure' => ['seat' => $secret + ['level' => 1]], 'whole' => ['secret_seat' => $secret], default => $secret
            }, \JSON_THROW_ON_ERROR));
        }

        // WHEN
        $entries = $this->document($this->readerOf($place, $visibility, false), '/objects/paper/' . self::id(5) . '/audit')['entries'];

        // THEN
        self::assertIsArray($entries);
        self::assertSame($expected, array_map(static function (mixed $entry): array {
            self::assertIsArray($entry);
            self::assertIsArray($entry['fields']);
            sort($entry['fields']);

            return $entry['fields'];
        }, $entries));
    }

    #[TestWith(['hide'])]
    #[TestWith(['mask'])]
    public function testWhatDependsThroughAFieldThatIsNotShownIsNotThere(string $visibility): void
    {
        // GIVEN
        $this->define('unit', [['name' => 'name', 'kind' => 'text']]);
        $this->define('annex', [['name' => 'number', 'kind' => 'integer'], ['name' => 'of_unit', 'kind' => 'reference', 'to' => 'unit', 'on_delete' => 'cascade', 'required' => true, 'classification' => 'secret']]);
        $this->write($this->connection, 'unit', 777, '{"name": "a"}');
        $this->write($this->connection, 'unit', 778, '{"name": "a"}');
        $this->write($this->connection, 'annex', 1, \sprintf('{"number": 1, "of_unit": "%s"}', self::UNIT));
        $token = StoredAccess::in(self::getContainer())->token('reader', ['unit' => ['classifications' => self::SHOW], 'annex' => ['classifications' => self::SHOW + ['secret' => $visibility]]]);
        $ask = fn(string $name): array => $this->ask($token, \sprintf('/objects/unit/%s?select=%s{number}', self::UNIT, $name));

        // THEN
        self::assertSame(400, $ask('annex')['status']);
        self::assertSame($ask('other')['body'], strtr($ask('annex')['body'], ['annex' => 'other']));
        $this->assertNothingPointsAtTheUnit($token);
        self::assertSame($visibility === 'hide' ? '{"number":1}' : '{"number":1,"of_unit":null}', json_encode($this->document($token, '/objects/annex/' . self::id(1))['content'], \JSON_THROW_ON_ERROR));
    }

    #[DataProvider('describedPlaces')]
    public function testAnObjectFitsTheSchemaItsReaderGets(string $place, string $visibility): void
    {
        // GIVEN
        $this->plant($place);
        $this->write($this->connection, 'paper', 3, \sprintf('{"number": 4%s}', match ($place) {
            'object' => ', "secret_text": "short"',
            'structure' => ', "seat": {"secret_text": "short"}',
            'entry' => ', "parts": [{"secret_text": "short"}, {"level": 1}]',
            default => '',
        }));
        $token = $this->readerOf($place, $visibility, false);

        // WHEN
        $schema = self::closed($this->ask($token, '/types/paper/schema')['body']);
        /** @var \stdClass&object{objects: list<\stdClass&object{content: \stdClass}>} $answer */
        $answer = json_decode($this->ask($token, '/objects/paper')['body'], flags: \JSON_THROW_ON_ERROR);

        // THEN
        self::assertCount(3, $answer->objects);

        foreach ($answer->objects as $object) {
            $error = new Validator()->validate($object->content, $schema)->error();
            self::assertNull($error, $error === null ? '' : json_encode([new ErrorFormatter()->format($error), $object->content], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE));
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function describedPlaces(): iterable
    {
        foreach (['object', 'structure', 'entry', 'list', 'whole'] as $place) {
            foreach (['show', 'mask', 'hide'] as $visibility) {
                yield $place . ', ' . $visibility => [$place, $visibility];
            }
        }
    }

    /** The same schema, which a member it does not name does not fit. */
    private static function closed(string $schema): \stdClass
    {
        $closed = json_decode(str_replace('"type":"object"', '"type":"object","additionalProperties":false', strtr($schema, ['["object","null"]' => '["object","null"],"additionalProperties":false'])), flags: \JSON_THROW_ON_ERROR);
        self::assertInstanceOf(\stdClass::class, $closed);

        return $closed;
    }

    private function plant(string $place, bool $withObjects = true): void
    {
        $this->define('unit', [['name' => 'name', 'kind' => 'text']]);
        $this->write($this->connection, 'unit', 777, '{"name": "a"}');
        $this->write($this->connection, 'unit', 778, '{"name": "a"}');
        $secrets = array_map(static fn(string $kind, array $about): array => self::field('secret_' . $kind, ['kind' => $kind] + $about[2], 'secret'), array_keys(self::KINDS), self::KINDS);
        $level = self::field('level', ['kind' => 'integer', 'filterable' => true]);
        $structure = static fn(array $fields): array => ['kind' => 'structure', 'fields' => $fields];
        $number = self::field('number', ['kind' => 'integer', 'filterable' => true]);
        /** @var array{list<array<string, mixed>>, list<array<string, mixed>>} $fields */
        $fields = match ($place) {
            'object' => [$secrets, []],
            'structure' => [[self::field('seat', $structure([$level, ...$secrets]))], [self::field('seat', $structure([$level]))]],
            'entry' => [[self::field('parts', ['kind' => 'list', 'of' => $structure([$level, ...$secrets])])], [self::field('parts', ['kind' => 'list', 'of' => $structure([$level])])]],
            'list' => [array_map(static fn(string $kind, array $about): array => self::field('secret_' . $kind, ['kind' => 'list', 'of' => ['kind' => $kind] + $about[2]], 'secret'), array_keys(self::KINDS), self::KINDS), []],
            'whole' => [[self::field('secret_seat', $structure([$level, ...$secrets]), 'secret'), self::field('secret_parts', ['kind' => 'list', 'of' => $structure([$level, ...array_map(static fn(array $one): array => array_diff_key($one, ['filterable' => true]), $secrets)])], 'secret')], []],
            default => self::fail('There is no such place.'),
        };
        [$paper, $other] = $fields;
        // With a file that is shown, so that the type has files for everybody.
        $scan = self::field('scan', ['kind' => 'file']);
        $this->define('paper', [$number, $scan, ...$paper], versioned: true, audited: true);
        $this->define('other', [$number, $scan, ...$other], versioned: true, audited: true);
        $this->define('holder', array_map(static fn(string $name): array => self::field('to_' . $name, ['kind' => 'reference', 'to' => $name]), ['paper', 'other']));

        if (!$withObjects) {
            return;
        }

        $path = (string) tempnam(sys_get_temp_dir(), 'file');
        file_put_contents($path, 'secret bytes');
        $file = match ($place) {
            'structure' => 'seat.secret_file', 'entry' => 'parts.secret_file', 'whole' => 'secret_seat.secret_file', default => 'secret_file'
        };
        $request = Request::create('/files/paper/' . self::FILE . '?field=' . $file, 'PUT', files: ['file' => new UploadedFile($path, 'plan.pdf', 'application/pdf', test: true)], server: ['CONTENT_TYPE' => 'multipart/form-data', 'HTTP_CALLER_IDENTITY' => 'anna']);
        self::assertSame(201, $this->handle($request)->getStatusCode());
        unlink($path);

        foreach (['paper', 'other'] as $type) {
            // The second write changes a secret too.
            foreach ([1 => 'x', 2 => ''] as $number => $change) {
                $this->write($this->connection, $type, 1, self::content($type, $place, $number, $change));
            }

            $this->write($this->connection, $type, 2, '{"number": 3}');
        }

        $this->write($this->connection, 'holder', 1, \sprintf('{"to_paper": "%1$s", "to_other": "%1$s"}', self::id(1)));
    }

    /**
     * @param array<string, mixed> $members
     *
     * @return array<string, mixed>
     */
    private static function field(string $name, array $members, string $classification = 'public'): array
    {
        return ['name' => $name, 'classification' => $classification, 'description' => 'A field.'] + $members;
    }

    private static function content(string $type, string $place, int $number, string $change): string
    {
        $secrets = array_combine(array_map(static fn(string $kind): string => 'secret_' . $kind, array_keys(self::KINDS)), array_column(self::KINDS, 0));
        $secrets['secret_text'] .= $change;
        $inside = ['level' => 5 + $number] + ($type === 'paper' ? $secrets : []);
        $more = match ($place) {
            'object' => $type === 'paper' ? $secrets : [],
            'structure' => ['seat' => $inside],
            // Of the second one nothing is left when it is hidden.
            'entry' => ['parts' => $type === 'paper' ? [$inside, ['secret_text' => $secrets['secret_text']], ['level' => 8]] : [$inside, ['level' => 8]]],
            'list' => $type === 'paper' ? array_map(static fn(mixed $value): array => [$value], $secrets) : [],
            default => $type === 'paper' ? ['secret_seat' => $inside, 'secret_parts' => [array_diff_key($inside, ['secret_file' => true])]] : [],
        };

        return json_encode(['number' => $number] + $more, \JSON_THROW_ON_ERROR);
    }

    /** @return array{array<string, mixed>, list<string>} the content of the first object, and what is masked in it */
    private static function masked(string $place): array
    {
        $names = array_map(static fn(string $kind): string => 'secret_' . $kind, array_keys(self::KINDS));
        $parts = array_combine($names, array_column(self::KINDS, 1));
        $at = static fn(string $within): array => array_map(static fn(string $name): string => $within . $name, $names);

        return match ($place) {
            'object' => [['number' => 2, 'scan' => null] + $parts, $at('/')],
            'structure' => [['number' => 2, 'scan' => null, 'seat' => ['level' => 7] + $parts], $at('/seat/')],
            'entry' => [['number' => 2, 'scan' => null, 'parts' => [['level' => 7] + $parts, ['secret_text' => '…żółć'], ['level' => 8]]], [...$at('/parts/0/'), '/parts/1/secret_text']],
            'list' => [['number' => 2, 'scan' => null] + array_fill_keys($names, null), $at('/')],
            default => [['number' => 2, 'scan' => null, 'secret_seat' => null, 'secret_parts' => null], ['/secret_seat', '/secret_parts']],
        };
    }

    private function readerOf(string $place, string $visibility, bool $filtered): string
    {
        $text = str_replace('integer', 'text', $secret = match ($place) {
            'structure' => 'seat.secret_integer', 'entry' => 'parts.secret_integer', 'whole' => 'secret_seat.secret_integer', default => 'secret_integer'
        });
        $rule = ['classifications' => self::SHOW + ['secret' => $visibility]];

        return StoredAccess::in(self::getContainer())->token('p' . $visibility, [
            'unit' => $rule,
            'holder' => $rule,
            'paper' => $rule + ($filtered ? ['filter' => \sprintf("%s == 778899112 and %s contains 'ZÓŁĆ' or number == 3", $secret, $text)] : []),
            'other' => $rule + ($filtered ? ['filter' => 'number > 0'] : []),
        ]);
    }

    /** @return list<string> that name no secret */
    private static function reads(): array
    {
        $object = '/objects/paper/' . self::id(1);

        return [
            '/types/paper', '/types/paper/schema', '/types?search=secret', '/objects/paper', '/objects/paper?select=*', '/objects/paper?limit=1&sort=-number', '/objects/paper?filter=number%3E1', $object, $object . '?select=*', $object . '?select=number',
            $object . '/revisions', $object . '/revisions/1', $object . '/revisions/2', $object . '/revisions/2?select=*', $object . '/audit', $object . '/referrers', '/files/paper/' . self::FILE, '/changes/paper',
            '/objects/holder/' . self::id(1) . '?select=to_paper{*}', '/objects/holder?select=to_paper{*}',
        ];
    }

    /** @return list<string> that name one */
    private static function requests(string $place): array
    {
        $object = '/objects/paper/' . self::id(1);
        $requests = self::comparisons($place);

        foreach (self::paths($place) as $path) {
            [$name, $inside] = [...explode('.', $path), null];
            $select = $inside === null ? $name : \sprintf('%s{%s}', $name, $inside);

            foreach ([$select, 'number,' . $select, $select . '{name}', $inside === null ? $name . '{*}' : \sprintf('%s{%s{*}}', $name, $inside)] as $asked) {
                $requests[] = $object . '?select=' . $asked;
            }

            foreach ([$select, $select . '{name}'] as $asked) {
                $requests[] = $object . '/revisions/2?select=' . $asked;
                $requests[] = '/objects/paper?select=' . $asked;
                $requests[] = '/objects/holder/' . self::id(1) . \sprintf('?select=to_paper{%s}', $asked);
            }
        }

        return $requests;
    }

    /** @return list<string> */
    private static function comparisons(string $place): array
    {
        $requests = [];

        foreach (self::paths($place) as $path) {
            foreach ([$path, $path . ' == null', $path . " == 'Zanzi'", $path . " contains 'zanzi'", $path . ' == 778899112', $path . ' in [1, 2]', \sprintf('number == 1 and (%s != 1 or number == "a")', $path)] as $filter) {
                $requests[] = '/objects/paper?filter=' . rawurlencode($filter);
            }

            $requests[] = '/objects/paper?sort=' . $path;
            $requests[] = '/objects/paper?sort=-' . $path;
        }

        return $requests;
    }

    /** @return list<string> pages after the first object in an order that only somebody else can ask for */
    private function cursors(string $place, string $everything): array
    {
        $requests = [];

        foreach (self::paths($place) as $path) {
            $page = $this->ask($everything, \sprintf('/objects/paper?limit=1&sort=%s', $path));

            if ($page['status'] === 200) {
                $next = ((array) json_decode($page['body'], true, flags: \JSON_THROW_ON_ERROR))['next'];
                self::assertIsString($next);
                $requests[] = \sprintf('/objects/paper?sort=%s&cursor=%s', $path, $next);
            }
        }

        self::assertCount(match ($place) {
            'object', 'structure' => 8, 'whole' => 8, default => 0
        }, $requests);

        return $requests;
    }

    /** @return list<string> of the secret fields */
    private static function paths(string $place): array
    {
        $names = array_map(static fn(string $kind): string => 'secret_' . $kind, array_keys(self::KINDS));
        $within = static fn(string $part): array => array_map(static fn(string $name): string => $part . '.' . $name, $names);

        return match ($place) {
            'structure' => $within('seat'),
            'entry' => $within('parts'),
            'whole' => ['secret_seat', 'secret_parts', ...$within('secret_seat'), ...$within('secret_parts')],
            default => $names,
        };
    }

    private function assertNothingPointsAtTheUnit(string $token): void
    {
        $referrers = fn(int $unit): string => $this->ask($token, '/objects/unit/' . self::id($unit) . '/referrers')['body'];
        self::assertJsonStringEqualsJsonString('{"referrers": []}', $referrers(777));
        self::assertSame($referrers(778), $referrers(777));
    }

    /** @param Answer $answer */
    private static function assertNothingIsIn(array $answer, string $path): void
    {
        $text = rawurldecode(json_encode($answer, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));

        foreach (self::NEEDLES as $needle) {
            // What was asked for may be repeated, and a definition has the options of a choice.
            if (!str_contains(rawurldecode($path), $needle) && !($needle === 'confidential' && $path === '/types/paper')) {
                self::assertStringNotContainsString($needle, $text, $path);
            }
        }
    }

    /**
     * @param Answer $answer
     *
     * @return Answer
     */
    private static function other(array $answer): array
    {
        return array_replace($answer, ['body' => strtr($answer['body'], ['paper' => 'other'])]);
    }

    /** @return Answer with nothing that depends on the time */
    private function ask(string $token, string $path): array
    {
        $response = $this->handle(Request::create($path, server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]));
        $headers = $response->headers->all();
        unset($headers['date']);
        ksort($headers);

        return ['headers' => $headers, 'status' => $response->getStatusCode(), 'body' => (string) $response->getContent()];
    }

    /** @return array<string, mixed> */
    private function document(string $token, string $path): array
    {
        $answer = $this->ask($token, $path);
        self::assertSame(200, $answer['status'], $answer['body']);
        /** @var array<string, mixed> $document */
        $document = json_decode($answer['body'], true, flags: \JSON_THROW_ON_ERROR);

        return $document;
    }

    private function handle(Request $request): Response
    {
        self::assertNotNull(self::$kernel);

        return self::$kernel->handle($request);
    }
}
