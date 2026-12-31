<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Files;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/** The framework says that every text is UTF-8. Of a file that somebody uploaded nobody knows it. */
#[AsEventListener(priority: -8)]
final readonly class PlainMediaType
{
    public function __invoke(ResponseEvent $event): void
    {
        $headers = $event->getResponse()->headers;

        if ($event->getRequest()->attributes->get('_route') === DownloadFileAction::ROUTE && $headers->has('Content-Type')) {
            $headers->set('Content-Type', explode(';', (string) $headers->get('Content-Type'))[0]);
        }
    }
}
