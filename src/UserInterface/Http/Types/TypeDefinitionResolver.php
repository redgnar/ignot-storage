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
    /** Every finding costs time and memory, and a short document can hold very many of them. */
    public const int MAX_BYTES = 512 * 1024;

    public function __construct(private TypeDefinitionParser $parser) {}

    /** @return iterable<TypeDefinition> */
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        if ($argument->getType() !== TypeDefinition::class) {
            return [];
        }

        return [$this->parser->parse(JsonBody::of($request, 'A type definition', self::MAX_BYTES))];
    }
}
