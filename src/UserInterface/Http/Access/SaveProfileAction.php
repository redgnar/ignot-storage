<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Access;

use App\Application\Access\SaveProfile;
use App\Domain\Access\Document\ProfileDocument;
use App\Domain\Access\ProfileName;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\ExpectedRevision;
use App\Domain\Objects\RevisionNumber;
use App\UserInterface\Http\CallerResolver;
use App\UserInterface\Http\Door\Door;
use App\UserInterface\Http\Objects\WriteRequestReader;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[AsController]
final readonly class SaveProfileAction
{
    public function __construct(private SaveProfile $saveProfile, private UrlGeneratorInterface $urls) {}

    #[Route('/profiles/{name}', name: 'save_profile', defaults: Door::MANAGEMENT_ONLY, methods: ['PUT'])]
    #[OA\Put(summary: 'Creates an access profile, or replaces it as a whole.', description: 'It says which objects of which types can be reached with it, and what is seen of them. What it does not name is not there.')]
    #[OA\Parameter(
        name: WriteRequestReader::EXPECTED_REVISION,
        in: 'header',
        description: 'The revision the profile has to be at, and 0 when there is to be none yet. Without it, the last one wins.',
        schema: new OA\Schema(type: 'integer', maximum: RevisionNumber::MAX, minimum: 0),
    )]
    #[OA\Parameter(name: WriteRequestReader::CALLER, in: 'header', description: CallerResolver::MEANING, schema: new OA\Schema(type: 'string', maxLength: CallerIdentity::MAX_LENGTH, minLength: 1))]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ProfileDocument'))]
    #[OA\Response(
        response: 201,
        description: 'The profile is new.',
        headers: [new OA\Header(header: 'Location', description: 'Where to read the profile.', schema: new OA\Schema(type: 'string')), new OA\Header(header: 'Object-Revision', description: 'The revision the profile is at.', schema: new OA\Schema(type: 'integer'))],
        content: new OA\JsonContent(required: ['name'], properties: [new OA\Property(property: 'name', type: 'string')]),
    )]
    #[OA\Response(response: 204, description: 'The profile existed, and is what was sent.', headers: [new OA\Header(header: 'Object-Revision', description: 'The revision the profile is at.', schema: new OA\Schema(type: 'integer'))])]
    #[OA\Response(response: 412, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 400, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 413, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 415, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 422, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 503, ref: '#/components/responses/Problem')]
    public function __invoke(ProfileName $name, ProfileDocument $profile, ?ExpectedRevision $expected, ?CallerIdentity $caller): Response
    {
        $saved = ($this->saveProfile)($name, $profile, $expected, $caller);
        $revision = ['Object-Revision' => (string) $saved->revision->value];

        return $saved->isNew
            ? new JsonResponse(['name' => $name->value], Response::HTTP_CREATED, ['Location' => $this->urls->generate('get_profile', ['name' => $name->value])] + $revision)
            : new Response(status: Response::HTTP_NO_CONTENT, headers: $revision);
    }
}
