<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use App\Application\Objects\GetObject;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\TypeName;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class GetObjectAction
{
    public function __construct(private GetObject $getObject) {}

    #[Route('/objects/{type}/{id}', name: 'get_object', requirements: ['type' => TypeName::PATTERN], methods: ['GET'])]
    #[OA\Get(summary: 'One object, with every field of its type.')]
    #[OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Response(response: 200, description: 'The object.', content: new OA\JsonContent(ref: '#/components/schemas/Object'))]
    #[OA\Response(response: 400, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 404, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 410, ref: '#/components/responses/Problem')]
    public function __invoke(TypeName $type, ObjectId $id): JsonResponse
    {
        $object = ($this->getObject)($type, $id);

        return ObjectJson::response(ObjectJson::of($object, $object->fields));
    }
}
