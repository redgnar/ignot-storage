<?php

declare(strict_types=1);

namespace App\Tests\Application\Access;

use App\Application\Access\ApplicationName;
use App\Application\Access\CheckAccessTokenRequest;
use App\Application\Access\CheckProfile;
use App\Application\Access\IssueAccessToken;
use App\Application\Access\IssuedToken;
use App\Application\Access\SavedProfile;
use App\Application\Access\SaveProfile;
use App\Application\Access\TrustedCaller;
use App\Application\Types\GetType;
use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\Exception\AccessTokenRequestNotValid;
use App\Domain\Access\Exception\ProfileNotValid;
use App\Domain\Access\ProfileName;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\ExpectedRevision;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinitionParser;
use App\Tests\Application\Access\Fake\InMemoryProfiles;
use App\Tests\Application\Access\Fake\InMemoryTokens;
use App\Tests\Application\Objects\Fake\ImmediateTransaction;
use App\Tests\Application\Types\Fake\InMemoryTypes;
use App\Tests\Application\Types\Fake\RememberedChanges;
use Ingot\Error\MappingError;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/** A contract has a unit, a number, a place, clauses, tags and a scan. */
abstract class AccessTestCase extends TestCase
{
    protected const string UNIT = '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11';

    protected InMemoryTypes $types;
    protected InMemoryTokens $tokens;
    protected InMemoryProfiles $profiles;
    protected MockClock $clock;
    protected RememberedChanges $journal;

    protected function setUp(): void
    {
        $this->types = new InMemoryTypes();
        $this->tokens = new InMemoryTokens();
        $this->profiles = new InMemoryProfiles($this->tokens);
        $this->journal = new RememberedChanges();
        $this->clock = new MockClock('2026-12-31 12:00:00');

        $this->define('{"name": "unit", "description": "A unit.", "fields": [{"name": "name", "kind": "text", "classification": "public", "description": "Its name."}]}');
        $this->define(\sprintf('{"name": "contract", "description": "A contract.", "fields": [%s]}', implode(',', [
            self::field('unit', '"kind": "reference", "to": "unit"'),
            self::field('number', '"kind": "integer", "filterable": true, "max": 99'),
            self::field('note', '"kind": "text"'),
            self::field('scan', '"kind": "file"'),
            self::field('place', '"kind": "structure", "fields": [' . self::field('city', '"kind": "text", "max_length": 5, "filterable": true') . ',' . self::field('plan', '"kind": "file"') . ']'),
            self::field('clauses', '"kind": "list", "of": {"kind": "structure", "fields": [' . self::field('level', '"kind": "integer", "filterable": true') . ']}'),
            self::field('photos', '"kind": "list", "of": {"kind": "file"}'),
            self::field('tags', '"kind": "list", "of": {"kind": "text", "max_length": 5, "filterable": true}'),
        ])));
    }

    protected function define(string $definition, bool $active = true): void
    {
        $type = Type::define($this->types->nextId(), new TypeDefinitionParser()->parse($definition), $this->clock->now());

        if ($active) {
            $type->activate();
        }

        $this->types->save($type);
    }

    protected function save(string $name, string $profile, ?ExpectedRevision $expected = null, ?string $by = null): SavedProfile
    {
        return new SaveProfile(new CheckProfile($this->types), new ImmediateTransaction(), $this->profiles, $this->journal, $this->clock)(new ProfileName($name), new AccessDocuments()->profile($profile), $expected, $by === null ? null : new CallerIdentity($by));
    }

    protected function issue(string $request, ?string $application = null): IssuedToken
    {
        return new IssueAccessToken(new ImmediateTransaction(), $this->profiles, new CheckAccessTokenRequest(new GetType($this->types)), $this->tokens, $this->clock)(new AccessDocuments()->accessTokenRequest($request), new TrustedCaller($application === null ? null : new ApplicationName($application)));
    }

    /**
     * @param list<string> $expected each a pointer, a code and what was found there
     * @param callable(): mixed $work
     *
     * @return list<string> the messages
     */
    protected static function assertRefused(array $expected, callable $work): array
    {
        try {
            $work();
        } catch (ProfileNotValid|AccessTokenRequestNotValid $refusal) {
            self::assertSame($expected, array_map(
                static fn(MappingError $finding): string => \sprintf('%s %s %s', $finding->pointer->toString(), $finding->code, json_encode($finding->input, \JSON_THROW_ON_ERROR)),
                $refusal->findings->errors,
            ));

            return array_map(static fn(MappingError $finding): string => $finding->message, $refusal->findings->errors);
        }

        self::fail('It was accepted.');
    }

    private static function field(string $name, string $members): string
    {
        return \sprintf('{"name": "%s", %s, "classification": "public", "description": "A field."}', $name, $members);
    }
}
