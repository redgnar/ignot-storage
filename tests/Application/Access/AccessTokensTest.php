<?php

declare(strict_types=1);

namespace App\Tests\Application\Access;

use App\Application\Access\Exception\AccessTokenRefused;
use App\Application\Access\FindReader;
use App\Application\Access\IssuedToken;
use App\Application\Access\Reader;
use App\Application\Access\RefusalReason;
use App\Application\Access\RemoveEndedTokens;
use App\Application\Access\WithdrawAccessToken;
use App\Domain\Access\AccessTokenText;
use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\GivenValue;
use App\Domain\Access\ProfileName;
use App\Domain\Objects\Signature;
use App\Domain\Types\TypeName;
use App\Tests\Application\Access\Fake\InMemoryAccess;
use App\Tests\Application\Objects\Fake\ImmediateTransaction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

final class AccessTokensTest extends AccessTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->save('worker', '{"description": "A.", "parameters": ["unit", "city"], "types": {"contract": {"filter": "unit == given.unit and place.city in [given.city, \'x\'] and tags != given.city"}, "unit": {}}}');
        $this->save('auditor', '{"description": "B.", "types": {"contract": {"classifications": {"public": "show"}}}}');
    }

    public function testATokenStandsForWhatWasAsked(): void
    {
        // WHEN
        $issued = $this->issue(\sprintf('{"profile": "worker", "actor": "u-17", "values": {"unit": "/objects/unit/%s", "city": "a"}}', self::UNIT));

        // THEN
        $token = $this->tokens->find($issued->text->hash()) ?? self::fail('There is no token.');
        self::assertSame('2026-12-31 12:15:00', $issued->endsAt->format('Y-m-d H:i:s'));
        self::assertEquals($issued->endsAt, $token->endsAt);
        self::assertSame(['worker', 'u-17', null], [$token->grant->profile->value, $token->grant->actor->value, $token->grant->only]);
        self::assertSame(['unit' => '/objects/unit/' . self::UNIT, 'city' => 'a'], array_column(array_map(static fn(GivenValue $value): array => [$value->parameter->value, $value->value], iterator_to_array($token->grant->values)), 1, 0));
    }

    #[DataProvider('files')]
    public function testATokenCanBeForOneFile(string $file): void
    {
        // WHEN
        $issued = $this->issue(self::forFile('contract', $file));

        // THEN
        self::assertSame($file, $this->find($issued->text)->only?->file->value);
        self::assertSame('2026-12-31 12:01:00', $issued->endsAt->format('Y-m-d H:i:s'));
    }

    /** @return iterable<string, array{string}> */
    public static function files(): iterable
    {
        yield 'of the object' => ['scan'];
        yield 'of a structure' => ['place.plan'];
    }

    /** @param list<string> $expected */
    #[DataProvider('refused')]
    public function testARequestThatDoesNotFitItsProfileIsRefused(string $request, array $expected): void
    {
        self::assertRefused($expected, fn(): IssuedToken => $this->issue($request));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function refused(): iterable
    {
        $worker = static fn(string $values): string => \sprintf('{"profile": "worker", "actor": "u-17", "values": {%s}}', $values);
        $unit = '"unit": "' . self::UNIT . '"';

        yield 'an unknown profile' => ['{"profile": "nobody", "actor": "u-17", "values": {"a": 1}}', ['/profile token.unknown_profile "nobody"']];
        yield 'a missing value' => [$worker($unit), ['/values/city token.missing_value null']];
        yield 'values the profile does not know' => [$worker($unit . ', "city": "a", "year": 1, "7": 2'), ['/values/year token.unknown_value 1', '/values/7 token.unknown_value 2']];
        yield 'a value that fits neither of its fields' => [$worker($unit . ', "city": "abcdef"'), ['/values/city token.value_not_valid "abcdef"', '/values/city token.value_not_valid "abcdef"']];
        yield 'values of another kind' => [$worker('"unit": ["a"], "city": null'), ['/values/unit token.value_not_valid ["a"]', '/values/city token.value_not_valid null', '/values/city token.value_not_valid null']];
        yield 'everything at once' => [$worker('"unit": "a", "b": 1'), ['/values/city token.missing_value null', '/values/b token.unknown_value 1', '/values/unit token.value_not_valid "a"']];
        yield 'a file for too long' => [self::forFile('contract', 'scan', 301), ['/valid_for token.too_long_for_a_file 301']];
        yield 'a file for too long, of a profile that is not there' => [strtr(self::forFile('contract', 'scan', 301), ['auditor' => 'nobody']), ['/valid_for token.too_long_for_a_file 301', '/profile token.unknown_profile "nobody"']];
        yield 'a file of a type the profile does not name' => [self::forFile('unit', 'scan'), ['/only/type token.unknown_type "unit"']];
        yield 'a field that is not there' => [self::forFile('contract', 'scans'), ['/only/file token.not_one_file "scans"']];
        yield 'a field that holds no file' => [self::forFile('contract', 'number'), ['/only/file token.not_one_file "number"']];
        yield 'a structure' => [self::forFile('contract', 'place'), ['/only/file token.not_one_file "place"']];
        yield 'a list of files' => [self::forFile('contract', 'photos'), ['/only/file token.not_one_file "photos"']];
    }

    public function testAValueHasToFitWhatItIsComparedWithInAWriteToo(): void
    {
        // GIVEN
        $this->save('writer', '{"description": "A.", "parameters": ["n"], "types": {"contract": {"classifications": {"public": "write"}, "may": {"change": {"filter": "number == given.n"}}}}}');

        // THEN
        self::assertRefused(['/values/n token.value_not_valid 100'], fn(): IssuedToken => $this->issue('{"profile": "writer", "actor": "u-17", "values": {"n": 100}}'));
        self::assertNotSame('', $this->issue('{"profile": "writer", "actor": "u-17", "values": {"n": 99}}')->text->value);
    }

    public function testAnApplicationNamesAnActorOfItsOwn(): void
    {
        // GIVEN
        $request = '{"profile":"auditor","actor":"archive/anna"}';

        // THEN
        self::assertRefused(['/actor token.foreign_actor "archive\\/anna"'], fn(): IssuedToken => $this->issue($request, 'billing'));
        self::assertNotSame('', $this->issue($request, 'archive')->text->value);
    }

    public function testAFindingSaysWhichFieldAValueIsComparedWith(): void
    {
        // WHEN
        $messages = self::assertRefused(['/values/city token.value_not_valid "abcdef"', '/values/city token.value_not_valid "abcdef"'], fn(): IssuedToken => $this->issue(\sprintf('{"profile": "worker", "actor": "u-17", "values": {"unit": "%s", "city": "abcdef"}}', self::UNIT)));

        // THEN
        self::assertSame('It is compared with the field "place.city" of the type "contract". The text has more than 5 characters.', $messages[0]);
        self::assertStringContainsString('"tags"', $messages[1]);
    }

    public function testATokenForAFileMayLastFiveMinutes(): void
    {
        self::assertSame('2026-12-31 12:05:00', $this->issue(self::forFile('contract', 'scan', 300))->endsAt->format('Y-m-d H:i:s'));
    }

    public function testATokenThatEndedWasWithdrawnOrNeverExistedIsRefusedAlike(): void
    {
        // GIVEN
        $ended = $this->issue('{"profile": "auditor", "actor": "u-17", "valid_for": 60}')->text;
        $withdrawn = $this->issue('{"profile": "auditor", "actor": "u-17"}')->text;
        $valid = $this->issue('{"profile": "auditor", "actor": "u-17", "valid_for": 61}')->text;

        // WHEN
        new WithdrawAccessToken(new ImmediateTransaction(), $this->tokens)($withdrawn);
        $this->clock->modify('+60 seconds');

        // THEN
        $messages = $reasons = [];

        foreach ([$ended, $withdrawn, AccessTokenText::random()] as $text) {
            try {
                $this->find($text);
                self::fail('The token was accepted.');
            } catch (AccessTokenRefused $refusal) {
                $messages[] = $refusal->getMessage();
                $reasons[] = [$refusal->reason, $refusal->profile?->value];
            }
        }

        self::assertSame(array_fill(0, 3, 'Reading needs a valid access token.'), $messages);
        self::assertSame([[RefusalReason::TokenEnded, 'auditor'], [RefusalReason::TokenUnknown, null], [RefusalReason::TokenUnknown, null]], $reasons);
        self::assertNotNull($this->find($valid)->ruleOf(new TypeName('contract')));
    }

    public function testOnlyTokensThatHaveEndedAreRemoved(): void
    {
        // GIVEN
        $this->issue('{"profile": "auditor", "actor": "u-17", "valid_for": 60}');
        $valid = $this->issue('{"profile": "auditor", "actor": "u-17", "valid_for": 61}')->text;
        $this->clock->modify('+60 seconds');
        $remove = new RemoveEndedTokens(new ImmediateTransaction(), $this->tokens, $this->clock);

        // THEN
        self::assertSame([1, 0], [$remove(), $remove()]);
        self::assertNotNull($this->tokens->find($valid->hash()));
    }

    public function testOnlyATokenForAFileIsTakenFromAnAddress(): void
    {
        // GIVEN
        $file = $this->issue(self::forFile('contract', 'scan'))->text;
        $usual = $this->issue('{"profile": "auditor", "actor": "u-17"}')->text;

        // THEN
        self::assertSame('scan', $this->find($file, true)->only?->file->value);
        self::assertSame('scan', $this->find($file)->only?->file->value);
        $this->expectExceptionObject(new AccessTokenRefused(RefusalReason::TokenInAddress));

        // WHEN
        $this->find($usual, true);
    }

    public function testATokenWithoutAValueItsProfileAsksForNowIsRefused(): void
    {
        // GIVEN
        $token = $this->issue('{"profile": "auditor", "actor": "u-17"}')->text;
        $this->save('auditor', '{"description": "B.", "types": {"contract": {}, "unit": {}}}');
        self::assertNotNull($this->find($token)->ruleOf(new TypeName('unit')));
        $this->save('auditor', '{"description": "B.", "parameters": ["n"], "types": {"contract": {"filter": "number == given.n"}, "unit": {}}}');

        // THEN
        $this->expectException(AccessTokenRefused::class);

        // WHEN
        $this->find($token);
    }

    /** @param list<string> $expected */
    #[DataProvider('changedTypes')]
    public function testAProfileThatNoLongerFitsItsTypeGetsNoTokens(string $rule, array $expected): void
    {
        // GIVEN
        $this->profiles->save(new AccessDocuments()->profile(\sprintf('{"description": "B.", "parameters": ["n"], "types": {"unit": {}, "contract": %s}}', $rule))->named(new ProfileName('auditor')), new Signature(null, new \DateTimeImmutable()));

        // THEN
        self::assertRefused($expected, fn(): IssuedToken => $this->issue('{"profile": "auditor", "actor": "u-17", "values": {"n": 100}}'));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function changedTypes(): iterable
    {
        $gone = '/profile token.profile_does_not_fit "auditor"';

        yield 'a filter with a field that is gone' => ['{"filter": "colour == given.n"}', [$gone]];
        yield 'a filter with a value its field cannot have now' => ['{"filter": "number == 100"}', [$gone]];
        yield 'a rule for a field that is gone' => ['{"filter": "number == given.n", "fields": {"colour": "hide"}}', [$gone, '/values/n token.value_not_valid 100']];
        yield 'both' => ['{"filter": "colour == given.n", "fields": {"colour": "hide"}}', [$gone]];
    }

    #[TestWith(['"scan": "hide"', 'scan'])]
    #[TestWith(['"scan": "mask"', 'scan'])]
    #[TestWith(['"place.plan": "hide"', 'place.plan'])]
    #[TestWith(['"place": "mask"', 'place.plan'])]
    #[TestWith(['', 'scan', 'internal'])]
    public function testAFileThatIsNotShownGetsNoToken(string $fields, string $file, string $shown = 'public'): void
    {
        // GIVEN
        $this->save('auditor', \sprintf('{"description": "B.", "types": {"contract": {"classifications": {"%s": "show"}, "fields": {%s}}}}', $shown, $fields));

        // WHEN
        $messages = [];

        foreach ([$file, 'nothing'] as $asked) {
            [$messages[]] = self::assertRefused([\sprintf('/only/file token.not_one_file "%s"', $asked)], fn(): IssuedToken => $this->issue(self::forFile('contract', $asked)));
        }

        // THEN
        self::assertSame($messages[1], strtr($messages[0], [$file => 'nothing']));
    }

    private function find(AccessTokenText $text, bool $inAddress = false): Reader
    {
        return new FindReader(new InMemoryAccess($this->tokens, $this->profiles), $this->clock)($text, $inAddress);
    }

    private static function forFile(string $type, string $file, int $seconds = 0): string
    {
        return \sprintf('{"profile": "auditor", "actor": "u-17", "only": {"type": "%s", "id": "%s", "file": "%s"}%s}', $type, self::UNIT, $file, $seconds === 0 ? '' : ', "valid_for": ' . $seconds);
    }
}
