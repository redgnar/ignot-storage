<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Access;

use App\Application\Access\DeleteProfile;
use App\Domain\Access\ProfileName;
use App\UserInterface\Http\Door\Door;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class DeleteProfileAction
{
    public function __construct(private DeleteProfile $deleteProfile) {}

    #[Route('/profiles/{name}', name: 'delete_profile', defaults: Door::MANAGEMENT_ONLY, methods: ['DELETE'])]
    #[OA\Delete(summary: 'Deletes an access profile, and ends every token that was issued for it.')]
    #[OA\Response(response: 204, description: 'The profile is deleted.')]
    #[OA\Response(response: 400, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 404, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 503, ref: '#/components/responses/Problem')]
    public function __invoke(ProfileName $name): Response
    {
        ($this->deleteProfile)($name);

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
