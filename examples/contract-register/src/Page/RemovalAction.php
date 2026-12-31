<?php

declare(strict_types=1);

namespace ContractRegister\Page;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

#[AsController]
final readonly class RemovalAction
{
    public function __construct(private RemovalPage $page) {}

    #[Route('/{section}/{id}/{removal}', name: 'removal', requirements: ['section' => Section::PATTERN, 'id' => Requirement::UUID_V7, 'removal' => Removal::PATTERN], methods: ['GET'])]
    public function __invoke(Section $section, string $id, Removal $removal, Request $request): Response
    {
        Writer::needed($request);

        return $this->page->show($section, $id, $removal);
    }
}
