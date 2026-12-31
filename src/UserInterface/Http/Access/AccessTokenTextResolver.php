<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Access;

use App\Domain\Access\AccessTokenText;
use App\Domain\Types\Exception\ValueNotValid;
use App\UserInterface\Http\Problem\RequestNotValid;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

/** Reads the token from its header. What it says about a wrong one never quotes it. */
final readonly class AccessTokenTextResolver implements ValueResolverInterface
{
    public const string HEADER = 'Authorization';

    /** @return iterable<AccessTokenText> */
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        if ($argument->getType() !== AccessTokenText::class) {
            return [];
        }

        try {
            return [new AccessTokenText(preg_match('/^Bearer +(\S+)$/iD', (string) $request->headers->get(self::HEADER), $parts) === 1 ? $parts[1] : '')];
        } catch (ValueNotValid $refusal) {
            throw new RequestNotValid([['header' => self::HEADER, 'code' => 'header.not_valid', 'message' => 'It is "Bearer", a space and the token. ' . $refusal->getMessage()]]);
        }
    }
}
