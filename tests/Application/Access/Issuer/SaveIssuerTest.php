<?php

declare(strict_types=1);

namespace App\Tests\Application\Access\Issuer;

use App\Application\Access\Issuer\DeleteIssuer;
use App\Application\Access\Issuer\Exception\IssuerNotFound;
use App\Application\Access\Issuer\GetIssuer;
use App\Domain\Access\Issuer\Exception\IssuerNotValid;
use App\Domain\Access\Issuer\IssuerName;
use App\Domain\Objects\Exception\UnexpectedRevision;
use App\Domain\Objects\ExpectedRevision;
use App\Tests\Application\Objects\Fake\ImmediateTransaction;
use Ingot\Error\MappingError;

final class SaveIssuerTest extends IssuersTestCase
{
    public function testAnIssuerHasARevisionAndItsAuthor(): void
    {
        // WHEN
        $answers = [$this->register(), $this->register(), $this->register(['description' => 'B.'], caller: 'bob'), $this->register(['description' => 'B.'], expected: 7, caller: 'carl')];

        // THEN
        self::assertSame([[true, 1], [false, 1], [false, 2], [false, 2]], $answers);
        $found = new GetIssuer($this->issuers)(new IssuerName('north'));
        self::assertSame(['B.', 'bob', '2026-12-31 12:00:00'], [$found->description->value, $found->changed->by->value, $found->changed->at->format('Y-m-d H:i:s')]);
    }

    public function testNobodySavesOverAnotherOne(): void
    {
        // GIVEN
        $this->register(expected: 0);

        foreach ([0, 2] as $expected) {
            // WHEN
            try {
                $this->register(['description' => 'B.'], expected: $expected);
                self::fail('It was saved.');
            } catch (UnexpectedRevision) {
                // THEN
                self::assertSame('A.', $this->issuers->find(new IssuerName('north'))?->description->value);
            }
        }

        self::assertSame([false, 2], $this->register(['description' => 'B.'], expected: 1));
    }

    public function testADeletedIssuerIsNotThere(): void
    {
        // GIVEN
        $name = new IssuerName('north');
        $delete = new DeleteIssuer(new ImmediateTransaction(), $this->issuers);
        $this->register();

        // WHEN
        try {
            $delete($name, new ExpectedRevision(2));
            self::fail('It was deleted.');
        } catch (UnexpectedRevision) {
            self::assertNotNull($this->issuers->find($name));
        }

        $delete($name, new ExpectedRevision(1));

        // THEN
        $this->expectExceptionObject(IssuerNotFound::named($name));
        $delete($name);
    }

    public function testAnIssuerIsHeldToItsProfiles(): void
    {
        $this->assertFound([
            '/values/city issuer.missing_value',
            '/profiles/2 issuer.unknown_profile',
            '/values/unit/fixed issuer.value_not_valid',
        ], ['profiles' => ['worker', 'auditor', 'nobody'], 'profile_claim' => 'p', 'values' => ['unit' => ['fixed' => 'north'], 'year' => ['claim' => 'y']]]);
        $this->assertFound(['/values/year issuer.unknown_value'], ['values' => ['unit' => ['claim' => 'u'], 'city' => ['fixed' => 'a'], 'year' => ['claim' => 'y']]]);
    }

    public function testEverythingWrongIsInOneAnswer(): void
    {
        $this->assertFound([
            '/keys/1/id issuer.repeated',
            '/keys/1/public_key issuer.key_not_valid',
            '/values/unit issuer.missing_value',
            '/values/city issuer.missing_value',
        ], ['values' => new \stdClass(), 'keys' => [$this->signer->registered(), ['algorithm' => 'RS256'] + $this->signer->registered()]]);
    }

    public function testTwoIssuersAreNotCalledTheSame(): void
    {
        // GIVEN
        $this->register();

        // THEN
        $this->assertFound(['/issuer issuer.taken'], [], 'south');
        self::assertSame([true, 1], $this->register(['issuer' => 'https://login.south.example'], 'south'));
    }

    /**
     * @param list<string> $expected
     * @param array<string, mixed> $members
     */
    private function assertFound(array $expected, array $members, string $name = 'north'): void
    {
        try {
            $this->register($members, $name);
            self::fail('It was saved.');
        } catch (IssuerNotValid $refusal) {
            self::assertSame($expected, array_map(static fn(MappingError $finding): string => $finding->pointer->toString() . ' ' . $finding->code, $refusal->findings->errors));
        }
    }
}
