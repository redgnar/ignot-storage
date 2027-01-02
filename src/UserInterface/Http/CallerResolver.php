<?php

declare(strict_types=1);

namespace App\UserInterface\Http;

use App\Domain\Objects\CallerIdentity;
use App\UserInterface\Http\Door\DoorKeeper;
use App\UserInterface\Http\Objects\WriteRequestReader;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

/** Who changes a type or a profile. Whoever does not say it has the name of the key, if there is one. */
final readonly class CallerResolver implements ValueResolverInterface
{
    public const string MEANING = 'Who changes it. Without it the name of the application key is kept, and nothing where there are no keys. ' . WriteRequestReader::OF_THE_APPLICATION;

    /** @return iterable<CallerIdentity|null> */
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        if ($argument->getType() !== CallerIdentity::class) {
            return [];
        }

        if (!$request->headers->has(WriteRequestReader::CALLER)) {
            return [DoorKeeper::callerOf($request)->identity()];
        }

        $read = new WriteRequestReader($request);
        $caller = $read->caller();

        return $caller === null ? throw $read->refusal() : [$caller];
    }
}
