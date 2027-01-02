<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use App\Application\Access\Exception\WriteNotAllowed;
use App\Application\Access\Reader;
use App\Application\Objects\WriteObject;
use App\Application\Objects\WriteSeenObject;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\TypeName;
use App\UserInterface\Http\Access\ReaderResolver;
use App\UserInterface\Http\Door\Door;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[AsController]
final readonly class WriteObjectAction
{
    public function __construct(private WriteObject $writeObject, private WriteSeenObject $writeSeenObject, private UrlGeneratorInterface $urls) {}

    #[Route('/objects/{type}/{id}', name: 'write_object', requirements: ['type' => TypeName::PATTERN], defaults: Door::MANAGEMENT_ONLY, methods: ['PUT'])]
    #[OA\Put(
        summary: 'Creates an object, or replaces its content.',
        description: 'The same content can be sent again, and changes nothing. A field that is left out has no value afterwards. It is 409 when another object has a value that only one can have. With "restore=true" it also brings back a deleted object of a versioned type, unless it was erased. With an access token only what its profile allows can be written, and what is not seen stays as it is.',
        security: [[], ['application' => []], ...ReaderResolver::SECURITY],
    )]
    #[OA\Parameter(name: 'id', in: 'path', required: true, description: 'A UUID of version 7, chosen by the caller.', schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Parameter(
        name: WriteRequestReader::CALLER,
        in: 'header',
        description: 'Who writes. It is kept with the object, and has to be there unless an access token says it. ' . WriteRequestReader::OF_THE_APPLICATION,
        schema: new OA\Schema(type: 'string', maxLength: CallerIdentity::MAX_LENGTH, minLength: 1),
    )]
    #[OA\Parameter(
        name: WriteRequestReader::EXPECTED_REVISION,
        in: 'header',
        description: 'The revision the object has to be at, 0 for one that must not exist yet. Without it, the last write wins.',
        schema: new OA\Schema(type: 'integer', maximum: RevisionNumber::MAX, minimum: 0),
    )]
    #[OA\RequestBody(required: true, description: 'The values, by the name of the field.', content: new OA\JsonContent(type: 'object', additionalProperties: true))]
    #[OA\Response(
        response: 201,
        description: 'The object is new.',
        headers: [
            new OA\Header(header: 'Location', description: 'The address of the object.', schema: new OA\Schema(type: 'string')),
            new OA\Header(header: 'Object-Revision', description: 'The revision the object is at.', schema: new OA\Schema(type: 'integer')),
        ],
        content: new OA\JsonContent(required: ['id'], properties: [new OA\Property(property: 'id', type: 'string', format: 'uuid')]),
    )]
    #[OA\Response(response: 204, description: 'The object existed, and has the content that was sent.', headers: [new OA\Header(header: 'Object-Revision', description: 'The revision the object is at.', schema: new OA\Schema(type: 'integer'))])]
    #[OA\Response(response: 400, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 401, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 403, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 404, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 409, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 410, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 412, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 413, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 415, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 422, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 503, ref: '#/components/responses/Problem')]
    public function __invoke(
        WriteObjectRequest $request,
        TypeName $type,
        #[MapQueryString(serializationContext: ['allow_extra_attributes' => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)]
        WriteObjectQuery $query = new WriteObjectQuery(),
    ): Response {
        if ($request->writer instanceof Reader) {
            $written = $query->restores()
                ? throw WriteNotAllowed::byAnyone($request->writer->profile)
                : ($this->writeSeenObject)($type, $request->id, $request->document, $request->writer, $request->expected);
        } else {
            $written = ($this->writeObject)($type, $request->id, $request->document, $request->writer, $request->expected, $query->restores());
        }

        $revision = ['Object-Revision' => (string) $written->revision->value];

        if (!$written->created) {
            return new Response(status: Response::HTTP_NO_CONTENT, headers: $revision);
        }

        return new JsonResponse(
            ['id' => $request->id->value],
            Response::HTTP_CREATED,
            ['Location' => $this->urls->generate('write_object', ['type' => $type->value, 'id' => $request->id->value])] + $revision,
        );
    }
}
