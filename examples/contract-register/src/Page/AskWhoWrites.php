<?php

declare(strict_types=1);

namespace ContractRegister\Page;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/** Whatever is sent has its question under the same address, so that is where the choice leads back to. */
final readonly class AskWhoWrites
{
    public function __construct(private UrlGeneratorInterface $urls) {}

    #[AsEventListener(priority: 16)]
    public function __invoke(ExceptionEvent $event): void
    {
        if ($event->getThrowable() instanceof NobodyChosen) {
            $event->setResponse(new RedirectResponse($this->urls->generate('employee', ['back' => $event->getRequest()->getRequestUri()]), Response::HTTP_SEE_OTHER));
        }
    }
}
