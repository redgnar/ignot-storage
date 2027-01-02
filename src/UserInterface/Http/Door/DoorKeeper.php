<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Door;

use App\Application\Access\ApplicationKey;
use App\Application\Access\Port\TrustedCallers;
use App\Application\Access\TrustedCaller;
use App\UserInterface\Http\HealthAction;
use Baldinof\RoadRunnerBundle\Event\WorkerStartEvent;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;

/** The only place that decides which requests this door lets in. */
final readonly class DoorKeeper
{
    public const string KEY = 'Application-Key';

    private const string CALLER = '_trusted_caller';

    /** @param \Closure(): TrustedCallers $callers a closure, because the public door needs no setting for them */
    public function __construct(
        private Door $door,
        #[AutowireServiceClosure(TrustedCallers::class)]
        private \Closure $callers,
    ) {}

    /** A setting that cannot be used ends the worker before it answers anybody. */
    #[AsEventListener]
    public function start(WorkerStartEvent $event): void
    {
        if ($this->door === Door::Management) {
            ($this->callers)();
        }
    }

    /** Before the router, so that a stranger does not learn what is there. */
    #[AsEventListener(priority: 33)]
    public function askWhoCalls(RequestEvent $event): void
    {
        $request = $event->getRequest();

        if ($this->door === Door::Public || $request->getPathInfo() === HealthAction::PATH) {
            return;
        }

        $key = $request->headers->get(self::KEY);

        $request->attributes->set(self::CALLER, ($this->callers)()->recognize($key === null ? null : new ApplicationKey($key)) ?? throw new UnknownApplication());
    }

    public static function callerOf(Request $request): TrustedCaller
    {
        $caller = $request->attributes->get(self::CALLER);

        return $caller instanceof TrustedCaller ? $caller : throw new \LogicException('Nobody was asked who calls.');
    }

    #[AsEventListener(priority: 31)]
    public function keepClosed(RequestEvent $event): void
    {
        if (!$this->door->answers($event->getRequest()->attributes->get(Door::DEFAULT))) {
            throw self::nothing();
        }
    }

    /** The router would say which methods the other door takes. */
    #[AsEventListener(priority: 32)]
    public function sayNothing(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();

        if ($this->door === Door::Public && ($exception instanceof MethodNotAllowedHttpException || $exception->getPrevious() instanceof ResourceNotFoundException)) {
            $event->setThrowable(self::nothing());
        }
    }

    private static function nothing(): NotFoundHttpException
    {
        return new NotFoundHttpException('There is nothing at this address.');
    }
}
