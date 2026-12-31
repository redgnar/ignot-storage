<?php

declare(strict_types=1);

namespace ContractRegister\Page;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Twig\Environment;

/** A browser says which site a form was sent from, so no token has to be kept anywhere. */
final readonly class OnlyFromTheseForms
{
    public function __construct(private Environment $twig) {}

    #[AsEventListener(priority: 64)]
    public function __invoke(RequestEvent $event): void
    {
        $request = $event->getRequest();

        if (!$request->isMethodSafe() && $request->headers->get('Origin') !== $request->getSchemeAndHttpHost()) {
            $event->setResponse(new Response($this->twig->render('refused.html.twig', ['status' => 403, 'reasons' => ['It was not sent from a form of these pages.']]), 403));
        }
    }
}
