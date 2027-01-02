<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Definitions;

use App\Application\Definitions\DefinitionsCursor;
use App\Application\Definitions\GetDefinitions;
use App\Application\Definitions\StoredType;
use App\Application\PageSize;
use App\UserInterface\Http\Door\Door;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class GetDefinitionsAction
{
    public function __construct(private GetDefinitions $getDefinitions) {}

    #[Route('/definitions', name: 'get_definitions', defaults: Door::MANAGEMENT_ONLY, methods: ['GET'])]
    #[OA\Get(summary: 'Every type and every access profile as it can be sent back: all types by name, and then all profiles by name.', description: 'The "next" of a page is the "cursor" of the one after it. A page ends before its "limit" when its definitions are large.')]
    #[OA\Response(
        response: 200,
        description: 'One page.',
        content: new OA\JsonContent(
            required: ['types', 'profiles', 'next'],
            properties: [
                new OA\Property(property: 'types', type: 'array', items: new OA\Items(
                    required: ['name', 'version', 'definition'],
                    properties: [
                        new OA\Property(property: 'name', type: 'string'),
                        new OA\Property(property: 'version', type: 'string', example: '1.0'),
                        new OA\Property(property: 'definition', ref: '#/components/schemas/TypeDefinition'),
                    ],
                )),
                new OA\Property(property: 'profiles', type: 'array', items: new OA\Items(
                    required: ['name', 'revision', 'profile'],
                    properties: [
                        new OA\Property(property: 'name', type: 'string'),
                        new OA\Property(property: 'revision', type: 'integer'),
                        new OA\Property(property: 'profile', ref: '#/components/schemas/ProfileDocument'),
                    ],
                )),
                new OA\Property(property: 'next', description: 'Null on the last page.', type: ['string', 'null']),
            ],
        ),
    )]
    #[OA\Response(response: 400, ref: '#/components/responses/Problem')]
    public function __invoke(
        #[MapQueryString(serializationContext: ['allow_extra_attributes' => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)]
        GetDefinitionsQuery $query = new GetDefinitionsQuery(),
    ): JsonResponse {
        $page = ($this->getDefinitions)(new PageSize($query->limit), ($query->cursor ?? '') === '' ? null : DefinitionsCursor::parse($query->cursor));
        $types = $profiles = [];

        foreach ($page->definitions as $one) {
            if ($one instanceof StoredType) {
                $types[] = \sprintf('{"name":"%s","version":"%s","definition":%s}', $one->name->value, $one->version->toString(), $one->definition->text);
            } else {
                $profiles[] = \sprintf('{"name":"%s","revision":%d,"profile":%s}', $one->name->value, $one->revision->value, $one->profile->text);
            }
        }

        return JsonResponse::fromJsonString(\sprintf(
            '{"types":[%s],"profiles":[%s],"next":%s}',
            implode(',', $types),
            implode(',', $profiles),
            json_encode($page->next?->toString(), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES),
        ));
    }
}
