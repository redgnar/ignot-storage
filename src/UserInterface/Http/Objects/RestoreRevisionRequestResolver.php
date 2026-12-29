<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

final readonly class RestoreRevisionRequestResolver implements ValueResolverInterface
{
    /** @return iterable<RestoreRevisionRequest> */
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        if ($argument->getType() !== RestoreRevisionRequest::class) {
            return [];
        }

        $read = new WriteRequestReader($request);
        [$id, $revision, $caller, $expected] = [$read->id(), $read->revision(), $read->caller(), $read->expectedRevision()];

        return $id === null || $revision === null || $caller === null || $read->isRefused()
            ? throw $read->refusal()
            : [new RestoreRevisionRequest($id, $revision, $caller, $expected)];
    }
}
