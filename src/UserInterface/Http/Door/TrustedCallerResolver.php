<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Door;

use App\Application\Access\TrustedCaller;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

final readonly class TrustedCallerResolver implements ValueResolverInterface
{
    /** @return iterable<TrustedCaller> */
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        return $argument->getType() === TrustedCaller::class ? [DoorKeeper::callerOf($request)] : [];
    }
}
