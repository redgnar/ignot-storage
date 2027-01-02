<?php

declare(strict_types=1);

namespace App\Tests\Application\Access\Issuer;

use App\Application\Access\Issuer\CheckIssuer;
use App\Application\Access\Issuer\SaveIssuer;
use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\Issuer\IssuerName;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\ExpectedRevision;
use App\Infrastructure\Access\LcobucciSignedTokens;
use App\Tests\Application\Access\AccessTestCase;
use App\Tests\Application\Access\Issuer\Fake\InMemoryIssuers;
use App\Tests\Application\Objects\Fake\ImmediateTransaction;
use App\Tests\TokenSigner;

/** The issuer in the north signs for the workers of a unit. Tokens are checked as in production: nothing outside is asked. */
abstract class IssuersTestCase extends AccessTestCase
{
    protected InMemoryIssuers $issuers;
    protected TokenSigner $signer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->issuers = new InMemoryIssuers();
        $this->signer = TokenSigner::es256();
        $this->save('worker', '{"description": "A.", "parameters": ["unit", "city"], "types": {"contract": {"filter": "unit == given.unit and place.city == given.city"}}}');
        $this->save('auditor', '{"description": "B.", "types": {"unit": {}}}');
    }

    /**
     * @param array<array-key, mixed> $members
     *
     * @return array{bool, int}
     */
    protected function register(array $members = [], string $name = 'north', ?int $expected = null, string $caller = 'anna'): array
    {
        $document = json_encode($members + [
            'description' => 'A.',
            'issuer' => 'https://login.north.example',
            'audience' => 'store',
            'keys' => [$this->signer->registered()],
            'profiles' => ['worker'],
            'values' => ['unit' => ['claim' => 'unit_id'], 'city' => ['fixed' => 'north']],
            'actor_claim' => 'sub',
        ], \JSON_THROW_ON_ERROR);
        $save = new SaveIssuer(new CheckIssuer($this->issuers, $this->profiles, $this->types, new LcobucciSignedTokens()), new ImmediateTransaction(), $this->issuers, $this->clock);
        $saved = $save(new IssuerName($name), new AccessDocuments()->issuer($document), new CallerIdentity($caller), $expected === null ? null : new ExpectedRevision($expected));

        return [$saved->isNew, $saved->revision->value];
    }
}
