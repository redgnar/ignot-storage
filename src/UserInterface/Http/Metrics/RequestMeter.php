<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Metrics;

use App\Application\Access\Exception\AccessRefusal;
use App\Application\Diagnostics\CountLists;
use App\Application\Metrics\Port\Metrics;
use App\Application\Metrics\RequestMeasures;
use App\Application\Metrics\RouteName;
use App\Application\Migrations\Port\FailureText;
use App\Application\Objects\ObjectPage;
use App\Application\Types\Exception\TypeNotFound;
use App\Domain\Types\TypeName;
use App\UserInterface\Http\Types\TypeNameResolver;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;

final readonly class RequestMeter
{
    public function __construct(private RequestMeasures $measures, private Metrics $metrics, private SlowRequestLog $slowRequests, private CountLists $countLists, private LoggerInterface $logger, private FailureText $failureText) {}

    #[AsEventListener(priority: 4096)]
    public function begin(RequestEvent $event): void
    {
        $this->measures->begin();
    }

    #[AsEventListener(priority: 4096)]
    public function refuse(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();

        if ($exception instanceof AccessRefusal || $exception instanceof TypeNotFound) {
            $this->measures->refuse();
        }
    }

    public function page(ObjectPage $page): void
    {
        $this->measures->objects(\count($page->objects));
    }

    /** The answer is sent by then, so nobody waits for this but the next request of the worker. */
    #[AsEventListener]
    public function finish(TerminateEvent $event): void
    {
        $attributes = $event->getRequest()->attributes;
        $route = $attributes->get('_route');
        $type = $attributes->get(TypeNameResolver::NAMED);

        try {
            $measured = $this->measures->finish(
                \is_string($route) ? RouteName::of($route) : RouteName::none(),
                $type instanceof TypeName ? $type : null,
                $event->getResponse()->getStatusCode(),
            );
            $this->metrics->request($measured);
            $this->slowRequests->tell($measured);

            // One that needs no database does not try to reach it for this.
            if ($measured->queries > 0) {
                ($this->countLists)($measured->list);
            }
        } catch (\Throwable $failure) {
            // The worker goes on, whatever became of its numbers.
            $this->logger->warning(\sprintf('A request was not measured: %s', $failure instanceof \Exception ? $this->failureText->of($failure) : $failure::class));
        }

        $this->measures->forget();
    }
}
