<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Types;

use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeDefinitionParser;
use App\UserInterface\Http\JsonBody;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

final readonly class TypeDefinitionResolver implements ValueResolverInterface
{
    public function __construct(private TypeDefinitionParser $parser) {}

    /** @return iterable<TypeDefinition> */
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        if ($argument->getType() !== TypeDefinition::class) {
            return [];
        }

        return [$this->parser->parse(JsonBody::of($request, 'A type definition', TypeDefinitionParser::MAX_BYTES))];
    }
}
