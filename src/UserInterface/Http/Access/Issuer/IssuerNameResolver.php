<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Access\Issuer;

use App\Domain\Access\Issuer\IssuerName;
use App\Domain\Types\Exception\NameNotValid;
use App\UserInterface\Http\Problem\RequestNotValid;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

#[AutoconfigureTag('controller.argument_value_resolver', ['priority' => 110])]
final readonly class IssuerNameResolver implements ValueResolverInterface
{
    /** @return iterable<IssuerName> */
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        if ($argument->getType() !== IssuerName::class) {
            return [];
        }

        try {
            return [new IssuerName($request->attributes->getString($argument->getName()))];
        } catch (NameNotValid $refusal) {
            throw new RequestNotValid([['parameter' => $argument->getName(), 'code' => 'path.not_valid', 'message' => $refusal->getMessage()]]);
        }
    }
}
