<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Access;

use App\Application\Access\Exception\AccessTokenRefused;
use App\Application\Access\Exception\WriteNotAllowed;
use App\Application\Access\FindReader;
use App\Application\Access\Reader;
use App\Application\Access\RefusalReason;
use App\Domain\Access\AccessTokenText;
use App\Domain\Types\Exception\ValueNotValid;
use App\UserInterface\Http\Objects\WriteObjectRequest;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;

/** An action that reads asks for the Reader first: arguments are resolved in order, so nothing is judged before the token. */
#[AutoconfigureTag('controller.argument_value_resolver', ['priority' => 110])]
final readonly class ReaderResolver implements ValueResolverInterface
{
    public const string PARAMETER = 'access_token';

    public const array SECURITY = [['token' => []], ['token' => [], 'application' => []]];

    private const string IN_ADDRESS = '_access_token';

    private const array ASK_FOR_IT = [Reader::class, AccessTokenText::class, WriteObjectRequest::class];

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
        return $argument->getType() === Reader::class ? [$this->reader($request)] : [];
    }

    /**
     * For what an application does without a token too.
     *
     * @return Reader|null null only when nothing in the request looks like a token
     *
     * @throws AccessTokenRefused
     */
    public function readerIfAny(Request $request): ?Reader
    {
        return self::hasToken($request) ? $this->reader($request) : null;
    }

    /** A token sent with a write is never passed over: what does not ask for one is not done with one. */
    #[AsEventListener]
    public function refuseWhereNotAsked(ControllerEvent $event): void
    {
        $request = $event->getRequest();

        if (!$event->isMainRequest() || $request->isMethodSafe() || !self::hasToken($request)) {
            return;
        }

        foreach (new \ReflectionFunction($event->getController()(...))->getParameters() as $parameter) {
            if (\in_array((string) $parameter->getType(), self::ASK_FOR_IT, true)) {
                return;
            }
        }

        throw WriteNotAllowed::byAnyone($this->reader($request)->profile);
    }

    private static function hasToken(Request $request): bool
    {
        return $request->headers->has(AccessTokenTextResolver::HEADER) || $request->attributes->has(self::IN_ADDRESS);
    }

    /** @throws AccessTokenRefused */
    private function reader(Request $request): Reader
    {
        $header = $request->headers->get(AccessTokenTextResolver::HEADER);
        $inAddress = $request->attributes->get(self::IN_ADDRESS);

        if ($header !== null && $inAddress !== null) {
            throw new AccessTokenRefused(RefusalReason::TokenInTwoPlaces);
        }

        try {
            $text = new AccessTokenText(match (true) {
                \is_string($inAddress) => $inAddress,
                default => AccessTokenTextResolver::inHeader($header),
            });
        } catch (ValueNotValid) {
            throw new AccessTokenRefused(RefusalReason::NoToken);
        }

        return ($this->findReader)($text, $inAddress !== null);
    }
}
