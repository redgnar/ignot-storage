<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use App\Application\Objects\WriteObject;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Types\TypeName;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[AsController]
final readonly class WriteObjectAction
{
    public function __construct(private WriteObject $writeObject, private UrlGeneratorInterface $urls) {}

    #[Route('/objects/{type}/{id}', name: 'write_object', requirements: ['type' => TypeName::PATTERN], methods: ['PUT'])]
    #[OA\Put(
        summary: 'Creates an object, or replaces its content.',
        description: 'The same content can be sent again, and changes nothing. A field that is left out has no value afterwards.',
    )]
    #[OA\Parameter(name: 'id', in: 'path', required: true, description: 'A UUID of version 7, chosen by the caller.', schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Parameter(
        name: WriteObjectRequest::CALLER_HEADER,
        in: 'header',
        required: true,
        description: 'Who writes. It is kept with the object and not checked.',
        schema: new OA\Schema(type: 'string', maxLength: CallerIdentity::MAX_LENGTH, minLength: 1),
    )]
    #[OA\Parameter(
        name: WriteObjectRequest::KEEP_REVISION_HEADER,
        in: 'header',
        description: 'Whether the state after the write is kept as a revision. Without it, a versioned type keeps one. "true" is refused for a type that is not versioned.',
        schema: new OA\Schema(type: 'boolean'),
    )]
    #[OA\RequestBody(required: true, description: 'The values, by the name of the field.', content: new OA\JsonContent(type: 'object'))]
    #[OA\Response(
        response: 201,
        description: 'The object is new.',
        headers: [new OA\Header(header: 'Location', description: 'The address of the object.', schema: new OA\Schema(type: 'string'))],
        content: new OA\JsonContent(required: ['id'], properties: [new OA\Property(property: 'id', type: 'string', format: 'uuid')]),
    )]
    #[OA\Response(response: 204, description: 'The object existed, and has the content that was sent.')]
    #[OA\Response(response: 400, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 404, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 409, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 413, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 415, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 422, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 503, ref: '#/components/responses/Problem')]
    public function __invoke(TypeName $type, WriteObjectRequest $request): Response
    {
        if (!($this->writeObject)($type, $request->id, $request->document, $request->caller, $request->keepRevision)) {
            return new Response(status: Response::HTTP_NO_CONTENT);
        }

        return new JsonResponse(
            ['id' => $request->id->value],
            Response::HTTP_CREATED,
            ['Location' => $this->urls->generate('write_object', ['type' => $type->value, 'id' => $request->id->value])],
        );
    }
}
