<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Access;

use App\Application\Access\ListProfiles;
use App\Application\Access\ProfileSummary;
use App\Application\PageSize;
use App\Domain\Access\ProfileName;
use App\UserInterface\Http\Door\Door;
use App\UserInterface\Http\Objects\ObjectJson;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class ListProfilesAction
{
    public function __construct(private ListProfiles $listProfiles) {}

    #[Route('/profiles', name: 'list_profiles', defaults: Door::MANAGEMENT_ONLY, methods: ['GET'])]
    #[OA\Get(summary: 'Access profiles, by name.', description: 'The "next" of a page is the "cursor" of the one after it.')]
    #[OA\Response(
        response: 200,
        description: 'One page of profiles.',
        content: new OA\JsonContent(
            required: ['profiles', 'next'],
            properties: [
                new OA\Property(property: 'profiles', type: 'array', items: new OA\Items(
                    required: ['name', 'description', 'changed_by', 'changed_at'],
                    properties: [
                        new OA\Property(property: 'name', type: 'string'),
                        new OA\Property(property: 'description', type: 'string'),
                        new OA\Property(property: 'changed_by', description: 'Null when nobody said who they are.', type: ['string', 'null']),
                        new OA\Property(property: 'changed_at', description: 'Null when it was saved before the store kept it.', type: ['string', 'null'], format: 'date-time'),
                    ],
                )),
                new OA\Property(property: 'next', description: 'Null on the last page.', type: ['string', 'null']),
            ],
        ),
    )]
    #[OA\Response(response: 400, ref: '#/components/responses/Problem')]
    public function __invoke(
        #[MapQueryString(serializationContext: ['allow_extra_attributes' => false], validationFailedStatusCode: Response::HTTP_BAD_REQUEST)]
        ListProfilesQuery $query = new ListProfilesQuery(),
    ): JsonResponse {
        $page = ($this->listProfiles)(new PageSize($query->limit), ($query->cursor ?? '') === '' ? null : new ProfileName($query->cursor));

        return new JsonResponse([
            'profiles' => array_map(
                static fn(ProfileSummary $profile): array => [
                    'name' => $profile->name->value,
                    'description' => $profile->description->value,
                    'changed_by' => $profile->changed?->by?->value,
                    'changed_at' => $profile->changed === null ? null : ObjectJson::moment($profile->changed->at),
                ],
                iterator_to_array($page->profiles),
            ),
            'next' => $page->next?->value,
        ]);
    }
}
