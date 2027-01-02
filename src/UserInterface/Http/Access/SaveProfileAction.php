<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Access;

use App\Application\Access\FindOpenedTypes;
use App\Application\Access\SaveProfile;
use App\Domain\Access\Document\ProfileDocument;
use App\Domain\Access\ProfileName;
use App\Domain\Types\TypeName;
use App\UserInterface\Http\Door\Door;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[AsController]
final readonly class SaveProfileAction
{
    public function __construct(private SaveProfile $saveProfile, private FindOpenedTypes $openedTypes, private UrlGeneratorInterface $urls) {}

    #[Route('/profiles/{name}', name: 'save_profile', defaults: Door::MANAGEMENT_ONLY, methods: ['PUT'])]
    #[OA\Put(summary: 'Creates an access profile, or replaces it as a whole.', description: 'It says which objects of which types can be reached with it, and what is seen of them. What it does not name is not there.')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ProfileDocument'))]
    #[OA\Response(
        response: 201,
        description: 'The profile is new.',
        headers: [new OA\Header(header: 'Location', description: 'Where to read the profile.', schema: new OA\Schema(type: 'string'))],
        content: new OA\JsonContent(required: ['name'], properties: [new OA\Property(property: 'name', type: 'string'), new OA\Property(property: 'opens', description: 'Only with a rule for every type: those of which something is seen now.', type: 'array', items: new OA\Items(type: 'string'))]),
    )]
    #[OA\Response(
        response: 200,
        description: 'The profile existed, and is what was sent. It has a rule for every type, and "opens" names those of which something is seen now.',
        content: new OA\JsonContent(required: ['name', 'opens'], properties: [new OA\Property(property: 'name', type: 'string'), new OA\Property(property: 'opens', type: 'array', items: new OA\Items(type: 'string'))]),
    )]
    #[OA\Response(response: 204, description: 'The profile existed, and is what was sent. It names each of its types.')]
    #[OA\Response(response: 400, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 413, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 415, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 422, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 503, ref: '#/components/responses/Problem')]
    public function __invoke(ProfileName $name, ProfileDocument $profile): Response
    {
        $isNew = ($this->saveProfile)($name, $profile);
        $opened = ($this->openedTypes)($name);

        if (!$isNew && $opened === null) {
            return new Response(status: Response::HTTP_NO_CONTENT);
        }

        return new JsonResponse(
            ['name' => $name->value] + ($opened === null ? [] : ['opens' => array_map(static fn(TypeName $type): string => $type->value, iterator_to_array($opened))]),
            $isNew ? Response::HTTP_CREATED : Response::HTTP_OK,
            $isNew ? ['Location' => $this->urls->generate('get_profile', ['name' => $name->value])] : [],
        );
    }
}
