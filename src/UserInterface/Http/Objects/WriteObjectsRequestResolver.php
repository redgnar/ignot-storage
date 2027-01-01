<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use App\Domain\Objects\Document\WritesDocuments;
use App\UserInterface\Http\JsonBody;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

final readonly class WriteObjectsRequestResolver implements ValueResolverInterface
{
    public const int MAX_BYTES = 4 * 1024 * 1024;

    public function __construct(private WritesDocuments $documents) {}

    /** @return iterable<WriteObjectsRequest> */
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        if ($argument->getType() !== WriteObjectsRequest::class) {
            return [];
        }

        $body = JsonBody::of($request, 'A request with several writes', self::MAX_BYTES);
        $read = new WriteRequestReader($request);
        $caller = $read->caller() ?? throw $read->refusal();

        return [new WriteObjectsRequest($caller, $this->documents->parse($body))];
    }
}
