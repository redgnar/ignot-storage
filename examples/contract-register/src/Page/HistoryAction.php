<?php

declare(strict_types=1);

namespace ContractRegister\Page;

use ContractRegister\Form\Names;
use ContractRegister\Store\HistoryEntry;
use ContractRegister\Store\StoreReader;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Twig\Environment;

#[AsController]
final readonly class HistoryAction
{
    public function __construct(private StoreReader $store, private Names $names, private Environment $twig) {}

    #[Route('/{section}/{id}/history', name: 'history', requirements: ['section' => Section::PATTERN, 'id' => Requirement::UUID_V7], methods: ['GET'])]
    public function __invoke(Section $section, string $id, Request $request): Response
    {
        $history = $this->store->history($section->type(), $id, $request->query->getInt('revision'), $request->query->getInt('change'));

        return new Response($this->twig->render('history.html.twig', [
            'subject' => Subject::read($this->store, $section, $id),
            'history' => $history,
            'writers' => $this->names->ofWriters(...array_map(static fn(HistoryEntry $entry) => $entry->changed, $history->entries)),
        ]));
    }
}
