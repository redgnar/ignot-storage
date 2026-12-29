<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Types;

use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeDefinitionParser;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;

final readonly class TypeDefinitionResolver implements ValueResolverInterface
{
    public function __construct(private TypeDefinitionParser $parser) {}

    /** @return iterable<TypeDefinition> */
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        if ($argument->getType() !== TypeDefinition::class) {
            return [];
        }

        if ($request->getContentTypeFormat() !== 'json') {
            throw new UnsupportedMediaTypeHttpException('A type definition is sent as application/json.');
        }

        return [$this->parser->parse($request->getContent())];
    }
}
