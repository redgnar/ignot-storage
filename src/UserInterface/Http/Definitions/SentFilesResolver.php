<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Definitions;

use App\Application\Definitions\Document\DefinitionsDocuments;
use App\Application\Definitions\SentFiles;
use App\UserInterface\Http\JsonBody;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

final readonly class SentFilesResolver implements ValueResolverInterface
{
    public const int MAX_BYTES = 2 * 1024 * 1024;

    public function __construct(private DefinitionsDocuments $documents) {}

    /** @return iterable<SentFiles> */
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        return $argument->getType() === SentFiles::class
            ? [$this->documents->parse(JsonBody::of($request, 'A directory', self::MAX_BYTES))]
            : [];
    }
}
