<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Files;

use App\Application\Files\UploadFile;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Types\TypeName;
use App\UserInterface\Http\Door\Door;
use App\UserInterface\Http\Objects\WriteRequestReader;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class UploadFileAction
{
    public function __construct(private UploadFile $uploadFile) {}

    #[Route('/files/{type}/{id}', name: 'upload_file', requirements: ['type' => TypeName::PATTERN], defaults: Door::MANAGEMENT_ONLY, methods: ['PUT'])]
    #[OA\Put(
        summary: 'Uploads a file for a field of a type.',
        description: 'The same file can be sent again, and changes nothing. Its id is then the value of the field.',
    )]
    #[OA\Parameter(name: 'id', in: 'path', required: true, description: 'A UUID of version 7, chosen by the caller.', schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Parameter(name: 'field', in: 'query', required: true, description: 'The file field it is for, such as "scan", or "items.photo" inside a structure or a list.', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(
        name: WriteRequestReader::CALLER,
        in: 'header',
        required: true,
        description: 'Who uploads. It is kept with the file. ' . WriteRequestReader::OF_THE_APPLICATION,
        schema: new OA\Schema(type: 'string', maxLength: CallerIdentity::MAX_LENGTH, minLength: 1),
    )]
    #[OA\RequestBody(required: true, description: 'One file, with its name and media type.', content: new OA\MediaType(
        mediaType: 'multipart/form-data',
        schema: new OA\Schema(required: [WriteRequestReader::FILE], properties: [new OA\Property(property: WriteRequestReader::FILE, type: 'string', format: 'binary')], type: 'object'),
    ))]
    #[OA\Response(response: 201, description: 'The file is stored.', content: new OA\JsonContent(required: ['id'], properties: [new OA\Property(property: 'id', type: 'string', format: 'uuid')]))]
    #[OA\Response(response: 204, description: 'The same file was stored before.')]
    #[OA\Response(response: 400, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 404, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 409, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 410, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 413, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 415, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 422, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 503, ref: '#/components/responses/Problem')]
    public function __invoke(
        TypeName $type,
        UploadFileRequest $request,
        #[MapQueryString(serializationContext: ['allow_extra_attributes' => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)]
        UploadFileQuery $query,
    ): Response {
        return ($this->uploadFile)($type, $request->id, $query->field, $request->file, $request->caller)
            ? new JsonResponse(['id' => $request->id->value], Response::HTTP_CREATED)
            : new Response(status: Response::HTTP_NO_CONTENT);
    }
}
