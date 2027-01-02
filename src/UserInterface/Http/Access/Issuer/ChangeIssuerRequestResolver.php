<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Access\Issuer;

use App\UserInterface\Http\Objects\WriteRequestReader;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

final readonly class ChangeIssuerRequestResolver implements ValueResolverInterface
{
    /** @return iterable<ChangeIssuerRequest> */
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        if ($argument->getType() !== ChangeIssuerRequest::class) {
            return [];
        }

        $read = new WriteRequestReader($request);
        [$caller, $expected] = [$read->caller(), $read->expectedRevision()];

        return $caller === null || $read->isRefused() ? throw $read->refusal() : [new ChangeIssuerRequest($caller, $expected)];
    }
}
