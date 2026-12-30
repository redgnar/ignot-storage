<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

final readonly class DeleteObjectRequestResolver implements ValueResolverInterface
{
    /** @return iterable<DeleteObjectRequest> */
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        if ($argument->getType() !== DeleteObjectRequest::class) {
            return [];
        }

        $read = new WriteRequestReader($request);
        [$id, $caller, $expected] = [$read->id(), $read->caller(), $read->expectedRevision()];

        return $id === null || $caller === null || $read->isRefused()
            ? throw $read->refusal()
            : [new DeleteObjectRequest($id, $caller, $expected)];
    }
}
