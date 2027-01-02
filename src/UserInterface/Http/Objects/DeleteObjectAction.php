<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use App\Application\Objects\DeleteObject;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\TypeName;
use App\UserInterface\Http\Door\Door;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class DeleteObjectAction
{
    public function __construct(private DeleteObject $deleteObject) {}

    #[Route('/objects/{type}/{id}', name: 'delete_object', requirements: ['type' => TypeName::PATTERN], defaults: Door::MANAGEMENT_ONLY, methods: ['DELETE'])]
    #[OA\Delete(
        summary: 'Deletes an object.',
        description: 'It can be sent again, and changes nothing then. What points at it keeps it, loses the reference or is deleted too, as each reference field says. An object of a versioned type can be brought back by restoring one of its revisions, unless it is deleted with "erase", which removes their content too and is for types that are "erasable".',
    )]
    #[OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Parameter(
        name: WriteRequestReader::CALLER,
        in: 'header',
        required: true,
        description: 'Who deletes. It is kept with the object. ' . WriteRequestReader::OF_THE_APPLICATION,
        schema: new OA\Schema(type: 'string', maxLength: CallerIdentity::MAX_LENGTH, minLength: 1),
    )]
    #[OA\Parameter(
        name: WriteRequestReader::EXPECTED_REVISION,
        in: 'header',
        description: 'The revision the object has to be at. Without it, the object is deleted whatever was written last.',
        schema: new OA\Schema(type: 'integer', maximum: RevisionNumber::MAX, minimum: 0),
    )]
    #[OA\Response(response: 204, description: 'The object is deleted.', headers: [new OA\Header(header: 'Object-Revision', description: 'The revision the object is at.', schema: new OA\Schema(type: 'integer'))])]
    #[OA\Response(response: 400, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 404, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 409, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 412, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 503, ref: '#/components/responses/Problem')]
    public function __invoke(
        TypeName $type,
        DeleteObjectRequest $request,
        #[MapQueryString(serializationContext: ['allow_extra_attributes' => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)]
        DeleteObjectQuery $query = new DeleteObjectQuery(),
    ): Response {
        $revision = ($this->deleteObject)($type, $request->id, $query->erases(), $request->caller, $request->expected);

        return new Response(status: Response::HTTP_NO_CONTENT, headers: ['Object-Revision' => (string) $revision->value]);
    }
}
