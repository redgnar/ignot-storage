<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Access\Issuer;

use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\Issuer\Document\IssuerDocument;
use App\UserInterface\Http\JsonBody;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

final readonly class IssuerDocumentResolver implements ValueResolverInterface
{
    public const int MAX_BYTES = 64 * 1024;

    public function __construct(private AccessDocuments $documents) {}

    /** @return iterable<IssuerDocument> */
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        return $argument->getType() === IssuerDocument::class
            ? [$this->documents->issuer(JsonBody::of($request, 'An issuer', self::MAX_BYTES))]
            : [];
    }
}
