<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Types;

use App\Application\Types\Exception\TypeNotFound;
use App\Domain\Types\Exception\NameNotValid;
use App\Domain\Types\TypeName;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

/** A type whose name cannot be one is not there. */
#[AutoconfigureTag('controller.argument_value_resolver', ['priority' => 110])]
final readonly class TypeNameResolver implements ValueResolverInterface
{
    /** Where the type the address names is found afterwards, whether it is there or not. */
    public const string NAMED = '_type_name';

    /** @return iterable<TypeName> */
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        if ($argument->getType() !== TypeName::class) {
            return [];
        }

        $name = $request->attributes->getString($argument->getName());

        try {
            $type = new TypeName($name);
        } catch (NameNotValid) {
            throw TypeNotFound::named($name);
        }

        $request->attributes->set(self::NAMED, $type);

        return [$type];
    }
}
