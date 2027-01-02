<?php

declare(strict_types=1);

namespace App\Application\Access\Issuer;

use App\Application\Access\Exception\AccessTokenRefused;
use App\Application\Access\RefusalReason;
use App\Domain\Access\AccessGrant;
use App\Domain\Access\GivenValue;
use App\Domain\Access\GivenValues;
use App\Domain\Access\Issuer\ClaimName;
use App\Domain\Access\Issuer\Claims;
use App\Domain\Access\Issuer\Issuer;
use App\Domain\Access\Profile;
use App\Domain\Access\ProfileName;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Types\Exception\ValueNotValid;
use Psr\Clock\ClockInterface;

/** Holds what an issuer has signed to its registration. The only place that decides what a signed token stands for. */
final readonly class CheckClaims
{
    /** How far the clocks of an issuer and of the store may be apart, in seconds. */
    public const int CLOCKS = 30;

    public function __construct(private ClockInterface $clock) {}

    /** @throws AccessTokenRefused */
    public function __invoke(OpenedIssuer $opened, Claims $claims): SignedAccess
    {
        $issuer = $opened->issuer;
        $audience = $claims->of(new ClaimName('aud'));

        if (!\is_array($audience) || !\in_array($issuer->audience->value, $audience, true)) {
            throw new AccessTokenRefused(RefusalReason::AnotherAudience, issuer: $issuer->name);
        }

        $reason = $this->time($issuer, $claims);

        if ($reason !== null) {
            throw new AccessTokenRefused($reason, issuer: $issuer->name);
        }

        $name = self::profile($issuer, $claims) ?? throw new AccessTokenRefused(RefusalReason::ProfileNotGiven, issuer: $issuer->name);
        $profile = $opened->profile($name) ?? throw new AccessTokenRefused(RefusalReason::ProfileGone, $name, $issuer->name);

        return new SignedAccess($issuer->name, new AccessGrant($name, self::values($issuer, $profile, $claims), self::actor($issuer, $name, $claims)), $profile);
    }

    private function time(Issuer $issuer, Claims $claims): ?RefusalReason
    {
        $now = $this->clock->now();
        [$issued, $ends, $begins] = [$claims->of(new ClaimName('iat')), $claims->of(new ClaimName('exp')), $claims->of(new ClaimName('nbf'))];
        $latest = $now->modify(\sprintf('+%d seconds', self::CLOCKS));

        return match (true) {
            !$issued instanceof \DateTimeImmutable || !$ends instanceof \DateTimeImmutable => RefusalReason::TimeMissing,
            $ends > $issued->modify(\sprintf('+%d seconds', $issuer->longestLife->seconds)) => RefusalReason::LifeTooLong,
            $issued > $latest || ($begins instanceof \DateTimeImmutable && $begins > $latest) => RefusalReason::NotYetValid,
            $ends <= $now->modify(\sprintf('-%d seconds', self::CLOCKS)) => RefusalReason::TokenEnded,
            $issuer->issuedAfter !== null && $issued <= new \DateTimeImmutable((string) $issuer->issuedAfter->value) => RefusalReason::IssuedTooEarly,
            default => null,
        };
    }

    private static function profile(Issuer $issuer, Claims $claims): ?ProfileName
    {
        return $issuer->profileClaim !== null && $claims->has($issuer->profileClaim)
            ? $issuer->profiles->named($claims->of($issuer->profileClaim))
            : $issuer->profiles->only();
    }

    private static function values(Issuer $issuer, Profile $profile, Claims $claims): GivenValues
    {
        $values = [];

        foreach ($profile->parameters as $parameter) {
            $from = $issuer->values->of($parameter)?->from;
            $value = $from instanceof ClaimName ? $claims->of($from) : $from?->value;

            if (!\is_scalar($value)) {
                throw new AccessTokenRefused($value === null ? RefusalReason::ValueMissing : RefusalReason::ClaimOfAnotherKind, $profile->name, $issuer->name);
            }

            $values[] = new GivenValue($parameter, $value);
        }

        return new GivenValues(...$values);
    }

    private static function actor(Issuer $issuer, ProfileName $profile, Claims $claims): CallerIdentity
    {
        $actor = $claims->of($issuer->actorClaim);

        try {
            $identity = \is_string($actor) && $actor !== '' ? new CallerIdentity($issuer->name->value . ':' . $actor) : null;
        } catch (ValueNotValid) {
            $identity = null;
        }

        return $identity ?? throw new AccessTokenRefused(RefusalReason::ActorUnfit, $profile, $issuer->name);
    }
}
