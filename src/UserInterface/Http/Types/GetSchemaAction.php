<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Types;

use App\Application\Access\Reader;
use App\Application\Types\ShowType;
use App\Domain\Types\TypeName;
use App\UserInterface\Http\Access\ReaderResolver;
use App\UserInterface\Http\Door\Door;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class GetSchemaAction
{
    public function __construct(private ShowType $showType) {}

    #[Route('/types/{name}/schema', name: 'get_schema', requirements: ['name' => TypeName::PATTERN], defaults: Door::BOTH, methods: ['GET'])]
    #[OA\Get(summary: 'The JSON Schema of the "content" an object of the type has for who reads, when nothing is selected. Hidden fields are missing, and a masked one is described by what its mask leaves.', security: ReaderResolver::SECURITY)]
    #[OA\Response(
        response: 200,
        description: 'A JSON Schema, draft 2020-12.',
        content: new OA\MediaType(mediaType: VisibleSchema::MEDIA_TYPE, schema: new OA\Schema(type: 'object')),
    )]
    #[OA\Response(response: 401, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 403, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 404, ref: '#/components/responses/Problem')]
    public function __invoke(Reader $reader, TypeName $name): Response
    {
        return new Response(VisibleSchema::write(($this->showType)($reader, $name)), headers: ['Content-Type' => VisibleSchema::MEDIA_TYPE]);
    }
}
