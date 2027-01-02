<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Door;

use App\UserInterface\Http\Access\AccessTokenTextResolver;
use Baldinof\RoadRunnerBundle\Event\WorkerStartEvent;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/** Tells a browser which pages may read the answers of the public door. Of cookies it never says anything, so none are sent. */
final readonly class PagesOfOtherOrigins
{
    private const int SECONDS_TO_REMEMBER = 600;

    /** @param \Closure(): AllowedOrigins $origins a closure, because the management door does not read the setting */
    public function __construct(
        private Door $door,
        #[AutowireServiceClosure(AllowedOrigins::class)]
        private \Closure $origins,
    ) {}

    /** A setting that cannot be used ends the worker before it answers anybody. */
    #[AsEventListener]
    public function start(WorkerStartEvent $event): void
    {
        $this->origins();
    }

    /** What a browser asks before a page reads. The answer is the same for every address, so it says nothing of what is there. */
    #[AsEventListener(priority: 128)]
    public function askedBefore(RequestEvent $event): void
    {
        $request = $event->getRequest();

        if ($request->getMethod() === 'OPTIONS' && $request->headers->has('Access-Control-Request-Method') && $this->allowed($request) !== null) {
            $event->setResponse(new Response(status: Response::HTTP_NO_CONTENT, headers: [
                'Access-Control-Allow-Methods' => 'GET, HEAD',
                'Access-Control-Allow-Headers' => AccessTokenTextResolver::HEADER . ', If-None-Match',
                'Access-Control-Max-Age' => (string) self::SECONDS_TO_REMEMBER,
            ]));
        }
    }

    #[AsEventListener]
    public function answer(ResponseEvent $event): void
    {
        if ($this->origins()?->areSome() !== true) {
            return;
        }

        $response = $event->getResponse();
        // Also without one: a cache would give the same answer to a page.
        $response->setVary('Origin', false);
        $origin = $this->allowed($event->getRequest());

        if ($origin !== null) {
            $response->headers->set('Access-Control-Allow-Origin', $origin);
            $response->headers->set('Access-Control-Expose-Headers', 'Content-Disposition, ETag, Retry-After');
        }
    }

    private function allowed(Request $request): ?string
    {
        $origin = $request->headers->get('Origin');

        return $origin !== null && $this->origins()?->allow($origin) === true ? $origin : null;
    }

    private function origins(): ?AllowedOrigins
    {
        return $this->door === Door::Public ? ($this->origins)() : null;
    }
}
