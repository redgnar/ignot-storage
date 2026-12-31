<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Migrations;

use App\Domain\Migrations\Document\MigrationDocuments;
use App\Domain\Migrations\MigrationRequest;
use App\UserInterface\Http\JsonBody;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

final readonly class MigrationRequestResolver implements ValueResolverInterface
{
    public const int MAX_BYTES = 1024 * 1024;

    public function __construct(private MigrationDocuments $documents) {}

    /** @return iterable<MigrationRequest> */
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        return $argument->getType() === MigrationRequest::class
            ? [$this->documents->parse(JsonBody::of($request, 'A migration', self::MAX_BYTES))]
            : [];
    }
}
