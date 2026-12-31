<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Migrations;

use App\Domain\Migrations\MigrationId;
use App\Domain\Types\Exception\ValueNotValid;
use App\UserInterface\Http\Problem\RequestNotValid;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

#[AutoconfigureTag('controller.argument_value_resolver', ['priority' => 110])]
final readonly class MigrationIdResolver implements ValueResolverInterface
{
    /** @return iterable<MigrationId> */
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        if ($argument->getType() !== MigrationId::class) {
            return [];
        }

        try {
            return [new MigrationId($request->attributes->getString($argument->getName()))];
        } catch (ValueNotValid $refusal) {
            throw new RequestNotValid([['parameter' => $argument->getName(), 'code' => 'path.not_valid', 'message' => $refusal->getMessage()]]);
        }
    }
}
