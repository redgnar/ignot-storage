<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Access;

use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\Document\ProfileDocument;
use App\UserInterface\Http\JsonBody;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

final readonly class ProfileDocumentResolver implements ValueResolverInterface
{
    public const int MAX_BYTES = 256 * 1024;

    public function __construct(private AccessDocuments $documents) {}

    /** @return iterable<ProfileDocument> */
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        return $argument->getType() === ProfileDocument::class
            ? [$this->documents->profile(JsonBody::of($request, 'A profile', self::MAX_BYTES))]
            : [];
    }
}
