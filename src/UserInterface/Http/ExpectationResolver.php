<?php

declare(strict_types=1);

namespace App\UserInterface\Http;

use App\Domain\Objects\ExpectedRevision;
use App\Domain\Types\ExpectedVersion;
use App\UserInterface\Http\Objects\WriteRequestReader;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

/** What a writer has seen of a type or a profile, from a header that can be left out. */
final readonly class ExpectationResolver implements ValueResolverInterface
{
    /** @return iterable<ExpectedRevision|ExpectedVersion|null> */
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        $read = new WriteRequestReader($request);
        $found = match ($argument->getType()) {
            ExpectedRevision::class => [$read->expectedRevision()],
            ExpectedVersion::class => [$read->expectedVersion()],
            default => [],
        };

        return $read->isRefused() ? throw $read->refusal() : $found;
    }
}
