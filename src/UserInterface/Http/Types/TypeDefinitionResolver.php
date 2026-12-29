<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Types;

use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeDefinitionParser;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;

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

        if ($request->getContentTypeFormat() !== 'json') {
            throw new UnsupportedMediaTypeHttpException('A type definition is sent as application/json.');
        }

        // One byte more than allowed tells that there is too much, whatever the length of the rest.
        $document = (string) stream_get_contents($request->getContent(true), self::MAX_BYTES + 1);

        if (\strlen($document) > self::MAX_BYTES) {
            throw new HttpException(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, \sprintf('A type definition has at most %d bytes.', self::MAX_BYTES));
        }

        return [$this->parser->parse($document)];
    }
}
