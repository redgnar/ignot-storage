<?php

declare(strict_types=1);

namespace ContractRegister\Page;

use ContractRegister\Store\StoreRefused;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Twig\Environment;

/** Shows a refusal as a page with what the store said. */
final readonly class RefusedByTheStore
{
    public function __construct(private Environment $twig) {}

    #[AsEventListener(priority: 16)]
    public function __invoke(ExceptionEvent $event): void
    {
        $refusal = $event->getThrowable();

        if ($refusal instanceof TransportExceptionInterface) {
            $event->setResponse(new Response($this->twig->render('refused.html.twig', ['status' => 503, 'reasons' => ['The store does not answer. Is it running?']]), 503));
        }

        if ($refusal instanceof StoreRefused && \in_array($refusal->status, [400, 401, 403, 404, 410, 422, 503], true)) {
            $event->setResponse(new Response($this->twig->render('refused.html.twig', ['status' => $refusal->status, 'reasons' => $refusal->reasons()]), $refusal->status));
        }
    }
}
