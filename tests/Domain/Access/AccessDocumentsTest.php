<?php

declare(strict_types=1);

namespace App\Tests\Domain\Access;

use App\Domain\Access\CheckedVersions;
use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\Document\AccessTokenRequestDocument;
use App\Domain\Access\Document\ProfileDocument;
use App\Domain\Access\Exception\AccessTokenRequestNotValid;
use App\Domain\Access\Exception\ProfileNotValid;
use App\Domain\Access\GivenValue;
use App\Domain\Access\ProfileName;
use App\Domain\Access\ProfileRules;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\TypeName;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class AccessDocumentsTest extends TestCase
{
    public function testARuleKnowsTheVersionItWasCheckedAgainst(): void
    {
        // GIVEN
        $document = new AccessDocuments()->profile('{"description": "A.", "types": {"contract": {}, "unit": {}}}');

        // WHEN
        $types = $document->named(new ProfileName('reader'), new CheckedVersions(['contract' => new MajorVersion(3)]))->types;

        // THEN
        self::assertSame([3, 1], [$types->of(new TypeName('contract'))?->checked->value, $types->of(new TypeName('unit'))?->checked->value]);
    }

    #[DataProvider('profiles')]
    public function testAProfileIsWrittenAsItCanBeReadAgain(string $sent, string $written): void
    {
        // GIVEN
        $documents = new AccessDocuments();

        // WHEN
        $profile = $documents->profile($sent)->named(new ProfileName('reader'));

        // THEN
        self::assertSame('reader', $profile->name->value);
        self::assertSame($written, $documents->write($profile));
        self::assertEquals($profile, $documents->profile($written)->named(new ProfileName('reader')));
    }

    /** @return iterable<string, array{string, string}> */
    public static function profiles(): iterable
    {
        $whole = '{"description":"Żółć / ok.","types":{"contract":{"filter":"unit == given.unit","classifications":{"internal":"show","pii":"mask"},"fields":{"name":"hide","place.city":"show"}},"unit":{}},"parameters":["unit"]}';

        yield 'everything' => [$whole, $whole];
        $writes = '{"description":"Writes.","types":{"contract":{"filter":"unit == given.unit","classifications":{"internal":"write"},"may":{"create":{"filter":"status == \'draft\'"},"change":{}}}}}';
        yield 'what may be written' => [$writes, $writes];
        yield 'what may be deleted' => ['{"description":"Deletes.","types":{"unit":{"may":{"delete":{}}}}}', '{"description":"Deletes.","types":{"unit":{"may":{"delete":{}}}}}'];
        yield 'nothing may be written' => ['{"description":"Reads.","types":{"unit":{"may":{}}}}', '{"description":"Reads.","types":{"unit":{}}}'];
        yield 'the same rule for two types' => ['{"description":"Two.","types":{"contract":{"fields":{"name":"hide"}},"unit":{"fields":{"name":"hide"}}}}', '{"description":"Two.","types":{"contract":{"fields":{"name":"hide"}},"unit":{"fields":{"name":"hide"}}}}'];
        yield 'members that say nothing' => [
            '{"parameters": [], "types": {"unit": {"classifications": {}, "fields": {}}}, "description": "Units."}',
            '{"description":"Units.","types":{"unit":{}}}',
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('refusedProfiles')]
    public function testEveryFindingInAProfileIsAtItsPointer(string $json, array $expected): void
    {
        try {
            // WHEN
            new AccessDocuments()->profile($json);
            self::fail('The profile was accepted.');
        } catch (ProfileNotValid $refusal) {
            // THEN
            self::assertSame($expected, self::written($refusal->findings));
            self::assertSame(\sprintf('The profile is not valid: %d finding(s).', \count($expected)), $refusal->getMessage());
        }
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function refusedProfiles(): iterable
    {
        yield 'not JSON' => ['{', [' source.malformed_json']];
        yield 'not JSON, with a key that is there twice' => ['{"a": 1, "a": 2', [' source.malformed_json']];
        yield 'keys that are there twice' => [
            '{"description": "a \\" { [ , \\\\", "types": {"a": {"filter": "x", "fields": {"b": "hide"}, "fields": {}, "f\\u0069lter": "y"}, "b": {"fields": {"b": "hide"}} , "a" : {}}, "x": [[1, {"7": 1}], {"y": "y", "7": 2, "7": 3}], "types": 1}',
            ['/types/a/fields source.repeated_key', '/types/a/filter source.repeated_key', '/types/a source.repeated_key', '/x/1/7 source.repeated_key', '/types source.repeated_key'],
        ];
        yield 'nothing' => ['{}', ['/description schema.required', '/types schema.required']];
        yield 'no type' => ['{"description": "A.", "types": {}}', ['/types schema.minProperties']];
        yield 'everything that is wrong' => [
            '{"name": "a", "description": " ", "parameters": ["a", "B"], "types": {"a": {"filter": " ", "masks": {}, "classifications": {"pii": "masked", "internal": "show"}}, "b": {"filter": null, "fields": []}, "c": 1}}',
            [
                '/description schema.pattern',
                '/types/a/filter schema.pattern',
                '/types/a/classifications/pii schema.enum',
                '/types/a/masks schema.additionalProperties',
                '/types/b/filter schema.type',
                '/types/b/fields schema.type',
                '/types/c schema.type',
                '/parameters/1 schema.pattern',
                '/name schema.additionalProperties',
            ],
        ];
    }

    public function testWhatASchemaCannotSayIsFoundToo(): void
    {
        // GIVEN
        $profile = new AccessDocuments()->profile('{"description": "A.", "parameters": ["a", "b", "a", "a"], "types": {"unit": {"classifications": {"pii": "mask", "PII": "show", "1": "show"}}}}');

        // WHEN
        $findings = ProfileRules::check($profile);

        // THEN
        self::assertSame([
            '/parameters/2 profile.duplicate_parameter',
            '/parameters/3 profile.duplicate_parameter',
            '/types/unit/classifications/PII profile.classification_not_valid',
            '/types/unit/classifications/1 profile.classification_not_valid',
        ], self::written($findings));
        self::assertSame(['It is the same as parameter 0.', 'It is the same as parameter 0.'], array_map(static fn(MappingError $finding): string => $finding->message, \array_slice($findings->errors, 0, 2)));
    }

    public function testAValueThatIsThereTwiceIsRefused(): void
    {
        try {
            // WHEN
            new AccessDocuments()->accessTokenRequest('{"profile": "reader", "actor": "u-17", "values": {"unit": "a", "unit": "b"}}');
            self::fail('The request was accepted.');
        } catch (AccessTokenRequestNotValid $refusal) {
            // THEN
            self::assertSame(['/values/unit source.repeated_key'], self::written($refusal->findings));
        }
    }

    public function testARequestForATokenIsRead(): void
    {
        // WHEN
        $request = new AccessDocuments()->accessTokenRequest('{"profile": "reader", "actor": "u-17", "values": {"unit": "a", "year": 2026}, "valid_for": 5, "only": {"type": "contract", "id": "0195C1A2-7B3E-7F10-9C44-2A6D5E8F0B11", "file": "scan"}}');

        // THEN
        $grant = $request->grant();
        self::assertSame(['reader', 'u-17', 5], [$grant->profile->value, $grant->actor->value, $request->validFor?->seconds]);
        self::assertSame([['unit', 'a'], ['year', 2026]], array_map(static fn(GivenValue $value): array => [$value->parameter->value, $value->value], iterator_to_array($grant->values)));
        self::assertSame(['contract', '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11', 'scan'], [$grant->only?->type->value, $grant->only?->object->value, $grant->only?->file->value]);
    }

    #[TestWith([1])]
    #[TestWith([86_400])]
    public function testTheLimitsOfALifetimeAreAllowed(int $seconds): void
    {
        self::assertSame($seconds, new AccessDocuments()->accessTokenRequest(\sprintf('{"profile": "reader", "actor": "u-17", "valid_for": %d}', $seconds))->validFor?->seconds);
    }

    /** Within alternatives, a finding would only say that none of them fits. */
    #[TestWith([ProfileDocument::class])]
    #[TestWith([AccessTokenRequestDocument::class])]
    public function testNoMemberIsAnAlternativeToNull(string $document): void
    {
        // GIVEN
        self::assertTrue(class_exists($document));

        // THEN
        self::assertStringNotContainsString('anyOf', json_encode(AccessDocuments::schemaOf($document)->document, \JSON_THROW_ON_ERROR));
    }

    public function testAValueThatIsNotOneIsNeverGranted(): void
    {
        // GIVEN
        $request = new AccessDocuments()->accessTokenRequest('{"profile": "reader", "actor": "u-17", "values": {"unit": ["a"]}}');

        // THEN
        $this->expectExceptionObject(new ValueNotValid('The parameter "unit" is given something that is not one value.'));

        // WHEN
        $request->grant();
    }

    /** @param list<string> $expected */
    #[DataProvider('refusedRequests')]
    public function testEveryFindingInARequestForATokenIsAtItsPointer(string $json, array $expected): void
    {
        try {
            // WHEN
            new AccessDocuments()->accessTokenRequest($json);
            self::fail('The request was accepted.');
        } catch (AccessTokenRequestNotValid $refusal) {
            // THEN
            self::assertSame($expected, self::written($refusal->findings));
            self::assertSame(\sprintf('The request for an access token is not valid: %d finding(s).', \count($expected)), $refusal->getMessage());
        }
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function refusedRequests(): iterable
    {
        $with = static fn(string $member): string => \sprintf('{"profile": "reader", "actor": "u-17", %s}', $member);

        yield 'not JSON' => ['', [' source.malformed_json']];
        yield 'nothing' => ['{}', ['/profile schema.required', '/actor schema.required']];
        yield 'no time at all' => [$with('"valid_for": 0'), ['/valid_for schema.minimum']];
        yield 'more than a day' => [$with('"valid_for": 86401'), ['/valid_for schema.maximum']];
        yield 'fields and masks' => [$with('"fields": {}, "masks": {}'), ['/fields schema.additionalProperties', '/masks schema.additionalProperties']];
        yield 'values without names' => [$with('"values": ["a"]'), ['/values schema.type']];
        yield 'a file that is not described' => [$with('"only": {"id": "1", "file": "a.b.c"}'), ['/only/type schema.required', '/only/id schema.pattern', '/only/file schema.pattern']];
        yield 'null for a file' => [$with('"only": null'), ['/only schema.type']];
        yield 'a person who cannot be written down' => ['{"profile": "Reader", "actor": "ż"}', ['/profile schema.pattern', '/actor schema.pattern']];
    }

    /** @return list<string> */
    private static function written(ErrorReport $findings): array
    {
        return array_map(static fn(MappingError $finding): string => $finding->pointer->toString() . ' ' . $finding->code, $findings->errors);
    }
}
