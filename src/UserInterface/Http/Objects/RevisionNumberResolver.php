<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\Exception\ValueNotValid;
use App\UserInterface\Http\Problem\RequestNotValid;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

#[AutoconfigureTag('controller.argument_value_resolver', ['priority' => 110])]
final readonly class RevisionNumberResolver implements ValueResolverInterface
{
    /** @return iterable<RevisionNumber> */
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        if ($argument->getType() !== RevisionNumber::class) {
            return [];
        }

        try {
            // What is not a whole number becomes 0, which no revision has.
            return [new RevisionNumber((int) filter_var($request->attributes->getString($argument->getName()), \FILTER_VALIDATE_INT))];
        } catch (ValueNotValid $refusal) {
            throw new RequestNotValid([['parameter' => $argument->getName(), 'code' => 'path.not_valid', 'message' => $refusal->getMessage()]]);
        }
    }
}
