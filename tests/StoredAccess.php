<?php

declare(strict_types=1);

namespace App\Tests;

use App\Application\Access\CheckProfile;
use App\Domain\Access\AccessGrant;
use App\Domain\Access\AccessToken;
use App\Domain\Access\AccessTokenRepository;
use App\Domain\Access\AccessTokenText;
use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\GivenValue;
use App\Domain\Access\GivenValues;
use App\Domain\Access\ParameterName;
use App\Domain\Access\ProfileName;
use App\Domain\Access\ProfileRepository;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\Signature;
use App\Domain\Types\TypeRepository;
use Symfony\Component\DependencyInjection\ContainerInterface;

/** Puts profiles and tokens where the service reads them, past its endpoints. */
final readonly class StoredAccess
{
    public function __construct(private ProfileRepository $profiles, private AccessTokenRepository $tokens, private CheckProfile $checkProfile) {}

    public static function in(ContainerInterface $container): self
    {
        $profiles = $container->get(ProfileRepository::class);
        $tokens = $container->get(AccessTokenRepository::class);
        $types = $container->get(TypeRepository::class);
        \assert($profiles instanceof ProfileRepository && $tokens instanceof AccessTokenRepository && $types instanceof TypeRepository);

        return new self($profiles, $tokens, new CheckProfile($types));
    }

    /**
     * @param array<string, mixed> $types the rules of the profile
     * @param array<string, string|int> $values
     */
    public function token(string $profile, array $types, array $values = [], string $end = '+1 hour'): string
    {
        $document = new AccessDocuments()->profile(json_encode(['description' => 'Reads.', 'parameters' => array_keys($values), 'types' => array_map(static fn(mixed $rule): object => (object) $rule, $types)], \JSON_THROW_ON_ERROR));
        $named = $document->named(new ProfileName($profile), $this->checkProfile->versions($document));
        $this->profiles->find($named->name) === null ? $this->profiles->add($named, new Signature(null, new \DateTimeImmutable())) : $this->profiles->save($named, new Signature(null, new \DateTimeImmutable()));
        $text = AccessTokenText::random();
        $given = new GivenValues(...array_map(static fn(string $name, string|int $value): GivenValue => new GivenValue(new ParameterName($name), $value), array_keys($values), $values));
        $this->tokens->add(new AccessToken($text->hash(), new AccessGrant(new ProfileName($profile), $given, new CallerIdentity('u-17')), new \DateTimeImmutable($end)));

        return $text->value;
    }
}
