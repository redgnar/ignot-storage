<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use App\Domain\Objects\ObjectId;
use App\Domain\Types\Exception\ValueNotValid;
use App\UserInterface\Http\Problem\RequestNotValid;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

#[AutoconfigureTag('controller.argument_value_resolver', ['priority' => 110])]
final readonly class ObjectIdResolver implements ValueResolverInterface
{
    /** @return iterable<ObjectId> */
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        if ($argument->getType() !== ObjectId::class) {
            return [];
        }

        try {
            return [new ObjectId($request->attributes->getString($argument->getName()))];
        } catch (ValueNotValid $refusal) {
            throw new RequestNotValid([['parameter' => $argument->getName(), 'code' => 'path.not_valid', 'message' => $refusal->getMessage()]]);
        }
    }
}
