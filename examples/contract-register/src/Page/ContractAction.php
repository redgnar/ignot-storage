<?php

declare(strict_types=1);

namespace ContractRegister\Page;

use ContractRegister\Store\Filter;
use ContractRegister\Store\ObjectType;
use ContractRegister\Store\ShownTypes;
use ContractRegister\Store\StoreReader;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Twig\Environment;

#[AsController]
final readonly class ContractAction
{
    public function __construct(private StoreReader $store, private ShownTypes $shown, private Lists $lists, private Environment $twig) {}

    #[Route('/contracts/{id}', name: 'contract', requirements: ['id' => Requirement::UUID_V7], defaults: ['section' => 'contracts'], methods: ['GET'])]
    public function __invoke(string $id): Response
    {
        $terms = array_filter([ObjectType::LeaseTerms, ObjectType::SupplyTerms], fn(ObjectType $type): bool => $this->shown->of($type)->isThere());
        $select = ['*', 'unit{name}', 'category{name}', $this->lists->counterparty(), ...array_map(static fn(ObjectType $type): string => $type->value . '{*}', $terms)];

        return new Response($this->twig->render('contract.html.twig', [
            'contract' => $this->store->one(ObjectType::Contract, $id, implode(',', $select)),
            'issues' => $this->lists->issues(new Filter()->equal('contract', $id)),
        ]));
    }
}
