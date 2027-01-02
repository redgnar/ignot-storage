<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Access;

use App\Application\Access\GetProfile;
use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\ProfileName;
use App\UserInterface\Http\Door\Door;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class GetProfileAction
{
    public function __construct(private GetProfile $getProfile, private AccessDocuments $documents) {}

    #[Route('/profiles/{name}', name: 'get_profile', defaults: Door::MANAGEMENT_ONLY, methods: ['GET'])]
    #[OA\Get(summary: 'One access profile, as it can be sent back. What says nothing is left out.')]
    #[OA\Response(response: 200, description: 'The profile.', headers: [new OA\Header(header: 'Object-Revision', description: 'The revision the profile is at.', schema: new OA\Schema(type: 'integer'))], content: new OA\JsonContent(ref: '#/components/schemas/ProfileDocument'))]
    #[OA\Response(response: 400, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 404, ref: '#/components/responses/Problem')]
    public function __invoke(ProfileName $name): JsonResponse
    {
        $profile = ($this->getProfile)($name);

        return JsonResponse::fromJsonString($this->documents->write($profile), headers: ['Object-Revision' => (string) $profile->revision->value]);
    }
}
