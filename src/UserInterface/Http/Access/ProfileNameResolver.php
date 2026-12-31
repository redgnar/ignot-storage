<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Access;

use App\Domain\Access\ProfileName;
use App\Domain\Types\Exception\NameNotValid;
use App\UserInterface\Http\Problem\RequestNotValid;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

#[AutoconfigureTag('controller.argument_value_resolver', ['priority' => 110])]
final readonly class ProfileNameResolver implements ValueResolverInterface
{
    /** @return iterable<ProfileName> */
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        if ($argument->getType() !== ProfileName::class) {
            return [];
        }

        try {
            return [new ProfileName($request->attributes->getString($argument->getName()))];
        } catch (NameNotValid $refusal) {
            throw new RequestNotValid([['parameter' => $argument->getName(), 'code' => 'path.not_valid', 'message' => $refusal->getMessage()]]);
        }
    }
}
