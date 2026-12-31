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

    /** @return string an empty one when there is none */
    public static function inHeader(#[\SensitiveParameter] ?string $header): string
    {
        return preg_match('/^Bearer +(\S+)$/iD', (string) $header, $parts) === 1 ? $parts[1] : '';
    }

    /** @return iterable<AccessTokenText> */
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        if ($argument->getType() !== AccessTokenText::class) {
            return [];
        }

        try {
            return [new AccessTokenText(self::inHeader($request->headers->get(self::HEADER)))];
        } catch (ValueNotValid $refusal) {
            throw new RequestNotValid([['header' => self::HEADER, 'code' => 'header.not_valid', 'message' => 'It is "Bearer", a space and the token. ' . $refusal->getMessage()]]);
        }
    }
}
