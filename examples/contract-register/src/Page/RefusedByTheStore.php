<?php

declare(strict_types=1);

namespace ContractRegister\Page;

use ContractRegister\Store\StoreRefused;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Twig\Environment;

/** Shows a refusal as a page, with what the store said if it was the store. */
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

        if ($refusal instanceof NotEverythingShown) {
            $event->setResponse(new Response($this->twig->render('refused.html.twig', ['status' => 403, 'reasons' => ['Your profile does not show everything. What it hides or masks would be lost when this is saved. Choose the whole register to change something.']]), 403));
        }

        if ($refusal instanceof StoreRefused && ($refusal->status < 500 || $refusal->status === 503)) {
            $event->setResponse(new Response($this->twig->render('refused.html.twig', ['status' => $refusal->status, 'reasons' => $refusal->reasons()]), $refusal->status));
        }
    }
}
