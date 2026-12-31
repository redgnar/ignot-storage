<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Access;

use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\Document\AccessTokenRequestDocument;
use App\UserInterface\Http\JsonBody;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

final readonly class AccessTokenRequestResolver implements ValueResolverInterface
{
    public const int MAX_BYTES = 64 * 1024;

    public function __construct(private AccessDocuments $documents) {}

    /** @return iterable<AccessTokenRequestDocument> */
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        return $argument->getType() === AccessTokenRequestDocument::class
            ? [$this->documents->accessTokenRequest(JsonBody::of($request, 'A request for an access token', self::MAX_BYTES))]
            : [];
    }
}
