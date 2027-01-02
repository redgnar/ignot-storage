<?php

declare(strict_types=1);

namespace App\Domain\Access\Document;

use App\Domain\Access\Exception\AccessTokenRequestNotValid;
use App\Domain\Access\Exception\ProfileNotValid;
use App\Domain\Access\Issuer\Document\IssuerDocument;
use App\Domain\Access\Issuer\Exception\IssuerNotValid;
use App\Domain\Access\Issuer\Issuer;
use App\Domain\Access\Profile;
use Ingot\Error\MappingFailed;
use Ingot\MapperBuilder;
use Ingot\Schema\Schema;
use Ingot\SchemaGen\SchemaGenerator;
use Ingot\Source;
use Ingot\TreeMapper;

/** Reads the documents somebody sends about access, each finding at its own pointer. */
final readonly class AccessDocuments
{
    private TreeMapper $mapper;

    public function __construct()
    {
        $this->mapper = MapperBuilder::create()->withSchemaResolver(self::schemaOf(...))->build();
    }

    /** @throws ProfileNotValid */
    public function profile(string $json): ProfileDocument
    {
        $repeated = RepeatedKeys::check($json);

        if (!$repeated->isEmpty()) {
            throw new ProfileNotValid($repeated);
        }

        try {
            return $this->mapper->map(ProfileDocument::class, Source::json($json));
        } catch (MappingFailed $refusal) {
            throw new ProfileNotValid($refusal->report());
        }
    }

    /** The shortest document that says the same. */
    public function write(Profile $profile): string
    {
        return json_encode($this->mapper->normalize(ProfileDocument::of($profile)), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
    }

    /** @throws AccessTokenRequestNotValid */
    public function accessTokenRequest(string $json): AccessTokenRequestDocument
    {
        $repeated = RepeatedKeys::check($json);

        if (!$repeated->isEmpty()) {
            throw new AccessTokenRequestNotValid($repeated);
        }

        try {
            return $this->mapper->map(AccessTokenRequestDocument::class, Source::json($json));
        } catch (MappingFailed $refusal) {
            throw new AccessTokenRequestNotValid($refusal->report());
        }
    }

    /** @throws IssuerNotValid */
    public function issuer(#[\SensitiveParameter] string $json): IssuerDocument
    {
        $repeated = RepeatedKeys::check($json);

        if (!$repeated->isEmpty()) {
            throw new IssuerNotValid($repeated);
        }

        try {
            return $this->mapper->map(IssuerDocument::class, Source::json($json));
        } catch (MappingFailed $refusal) {
            throw new IssuerNotValid($refusal->report());
        }
    }

    /** The shortest document that says the same. */
    public function writeIssuer(Issuer $issuer): string
    {
        return json_encode($this->mapper->normalize(IssuerDocument::of($issuer)), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION);
    }

    /** @param class-string $document */
    public static function schemaOf(string $document): Schema
    {
        $schema = json_decode(json_encode(new SchemaGenerator()->generate($document)->document, \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR);

        return Schema::fromJson(json_encode(self::withoutNull($schema), \JSON_THROW_ON_ERROR));
    }

    /** A member that can be null would be an alternative, and whatever is wrong inside it one finding at the whole. */
    private static function withoutNull(mixed $schema): mixed
    {
        if (!\is_array($schema)) {
            return $schema;
        }

        return self::withoutNull(($schema['anyOf'] ?? null) !== null && \is_array($schema['anyOf']) ? $schema['anyOf'][0] : null) ?? array_map(self::withoutNull(...), $schema);
    }
}
