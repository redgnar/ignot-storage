<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Types;

use App\Application\Access\Reader;
use App\Application\Types\ShowType;
use App\Domain\Access\WriteAction;
use App\Domain\Types\TypeName;
use App\UserInterface\Http\Access\ReaderResolver;
use App\UserInterface\Http\Door\Door;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class GetTypeAction
{
    public function __construct(private ShowType $showType, private VisibleDefinition $definitions) {}

    #[Route('/types/{name}', name: 'get_type', requirements: ['name' => TypeName::PATTERN], defaults: Door::BOTH, methods: ['GET'])]
    #[OA\Get(summary: 'One type, as it was defined. Members that have their default value are left out, and so are the hidden fields, the lookups and the entries of "unique" that a hidden or masked one is in, and the "to" of a reference to a type that does not exist for who reads.', security: ReaderResolver::SECURITY)]
    #[OA\Response(
        response: 200,
        description: 'The type.',
        content: new OA\JsonContent(
            required: ['version', 'definition'],
            properties: [
                new OA\Property(property: 'version', type: 'string', example: '1.0'),
                new OA\Property(property: 'definition', ref: '#/components/schemas/TypeDefinition'),
                new OA\Property(property: 'may', description: 'What can be done with the objects of the type with this token. Left out for nothing. Which objects it is for is not said.', type: 'array', items: new OA\Items(type: 'string', enum: WriteAction::class)),
            ],
        ),
    )]
    #[OA\Response(response: 401, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 403, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 404, ref: '#/components/responses/Problem')]
    public function __invoke(Reader $reader, TypeName $name): JsonResponse
    {
        $type = ($this->showType)($reader, $name);
        $may = array_values(array_filter(WriteAction::cases(), $type->may(...)));

        return JsonResponse::fromJsonString(\sprintf(
            '{"version":"%s","definition":%s%s}',
            $type->visible->type->version->toString(),
            $this->definitions->write($type),
            $may === [] ? '' : ',"may":' . json_encode($may, \JSON_THROW_ON_ERROR),
        ));
    }
}
