<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Access;

use App\Application\Access\Exception\AccessTokenRefused;
use App\Application\Access\FindReader;
use App\Application\Access\Reader;
use App\Application\Access\RefusalReason;
use App\Domain\Access\AccessTokenText;
use App\Domain\Access\Issuer\SignedTokenText;
use App\Domain\Types\Exception\ValueNotValid;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Event\RequestEvent;

/** An action that reads asks for the Reader first: arguments are resolved in order, so nothing is judged before the token. */
#[AutoconfigureTag('controller.argument_value_resolver', ['priority' => 110])]
final readonly class ReaderResolver implements ValueResolverInterface
{
    public const string PARAMETER = 'access_token';

    public const array SECURITY = [['token' => []], ['token' => [], 'application' => []]];

    private const string IN_ADDRESS = '_access_token';

    public function __construct(private FindReader $findReader) {}

    /** Before the router, which logs the address. */
    #[AsEventListener(priority: 64)]
    public function takeOutOfAddress(RequestEvent $event): void
    {
        $request = $event->getRequest();

        if (!$request->query->has(self::PARAMETER)) {
            return;
        }

        $request->attributes->set(self::IN_ADDRESS, $request->query->all()[self::PARAMETER]);
        $request->query->remove(self::PARAMETER);
        $request->server->set('QUERY_STRING', http_build_query($request->query->all()));
    }

    /**
     * @return iterable<Reader>
     *
     * @throws AccessTokenRefused
     */
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        if ($argument->getType() !== Reader::class) {
            return [];
        }

        $header = $request->headers->get(AccessTokenTextResolver::HEADER);
        $inAddress = $request->attributes->get(self::IN_ADDRESS);

        if ($header !== null && $inAddress !== null) {
            throw new AccessTokenRefused(RefusalReason::TokenInTwoPlaces);
        }

        $sent = \is_string($inAddress) ? $inAddress : AccessTokenTextResolver::inHeader($header);

        try {
            $text = SignedTokenText::isMeant($sent) ? new SignedTokenText($sent) : new AccessTokenText($sent);
        } catch (ValueNotValid) {
            throw new AccessTokenRefused(SignedTokenText::isTooLong($sent) ? RefusalReason::TokenTooLarge : RefusalReason::NoToken);
        }

        return [($this->findReader)($text, $inAddress !== null)];
    }
}
