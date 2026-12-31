<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Types;

use App\Application\Access\Reader;
use App\Application\Access\VisibleType;
use App\Application\Types\ShowType;
use App\Domain\Types\TypeDefinitionParser;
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
    public function __construct(private ShowType $showType, private TypeDefinitionParser $definitions) {}

    #[Route('/types/{name}', name: 'get_type', requirements: ['name' => TypeName::PATTERN], defaults: Door::BOTH, methods: ['GET'])]
    #[OA\Get(summary: 'One type, as it was defined. Members that have their default value are left out, and so is the "to" of a reference to a type that does not exist for who reads.', security: ReaderResolver::SECURITY)]
    #[OA\Response(
        response: 200,
        description: 'The type.',
        content: new OA\JsonContent(
            required: ['version', 'definition'],
            properties: [
                new OA\Property(property: 'version', type: 'string', example: '1.0'),
                new OA\Property(property: 'definition', ref: '#/components/schemas/TypeDefinition'),
            ],
        ),
    )]
    #[OA\Response(response: 401, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 403, ref: '#/components/responses/Problem')]
    #[OA\Response(response: 404, ref: '#/components/responses/Problem')]
    public function __invoke(Reader $reader, TypeName $name): JsonResponse
    {
        $visible = ($this->showType)($reader, $name);

        return JsonResponse::fromJsonString(\sprintf(
            '{"version":"%s","definition":%s}',
            $visible->type->version->toString(),
            self::withoutUnknown($visible, $this->definitions->write($visible->type->definition)),
        ));
    }

    /** A reference still shows that it points at something, and not at what. */
    private static function withoutUnknown(VisibleType $visible, string $definition): string
    {
        $flags = \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION;
        /** @var \stdClass&object{fields: list<\stdClass>} $document */
        $document = json_decode($definition, flags: $flags);

        foreach ($document->fields as $field) {
            $whole = ($field->of ?? null) instanceof \stdClass ? $field->of : $field;

            foreach ([$whole, ...(\is_array($whole->fields ?? null) ? $whole->fields : [])] as $one) {
                if ($one instanceof \stdClass && \is_string($one->to ?? null) && !$visible->knows(new TypeName($one->to))) {
                    unset($one->to);
                }
            }
        }

        return json_encode($document, $flags);
    }
}
