<?php

declare(strict_types=1);

namespace ContractRegister\Page;

use ContractRegister\Store\Filter;
use ContractRegister\Store\ObjectType;
use ContractRegister\Store\StoreReader;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Twig\Environment;

#[AsController]
final readonly class ContractAction
{
    private const string SELECT = '*,unit{name},category{name},counterparty{name,first_name},lease_terms{premises,area,deposit,includes},supply_terms{*}';

    public function __construct(private StoreReader $store, private Environment $twig) {}

    #[Route('/contracts/{id}', name: 'contract', requirements: ['id' => Requirement::UUID_V7], defaults: ['section' => 'contracts'], methods: ['GET'])]
    public function __invoke(string $id): Response
    {
        return new Response($this->twig->render('contract.html.twig', [
            'contract' => $this->store->one(ObjectType::Contract, $id, self::SELECT),
            'issues' => $this->store->page(ObjectType::Issue, CounterpartyAction::ISSUES, new Filter()->equal('contract', $id), '-happened_on'),
        ]));
    }
}
