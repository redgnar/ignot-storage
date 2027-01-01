<?php

declare(strict_types=1);

namespace ContractRegister\Page;

use ContractRegister\Store\Filter;
use ContractRegister\Store\ObjectPage;
use ContractRegister\Store\ObjectType;
use ContractRegister\Store\StoredObject;
use ContractRegister\Store\StoreReader;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Twig\Environment;

#[AsController]
final readonly class CounterpartyAction
{
    private const string SELECT = '*,unit{name},contact{first_name,last_name,email},relations{kind,since,other{name,first_name}},counterparty_address{kind,street,postal_code,city}';

    public const string ISSUES = 'number,status,happened_on,amount_claimed,amount_settled,contract{number},handler{first_name,last_name}';

    private const int CONTRACTS = 20;

    public function __construct(private StoreReader $store, private Environment $twig) {}

    #[Route('/counterparties/{id}', name: 'counterparty', requirements: ['id' => Requirement::UUID_V7], defaults: ['section' => 'counterparties'], methods: ['GET'])]
    public function __invoke(string $id, Request $request): Response
    {
        $parameters = ListParameters::of($request);
        $counterparty = $this->store->one(ObjectType::Counterparty, $id, self::SELECT);
        $contracts = $this->store->page(ObjectType::Contract, ContractsAction::SELECT, new Filter()->equal('counterparty', $id), '-starts_on', $parameters->get('cursor'), self::CONTRACTS);

        return new Response($this->twig->render('counterparty.html.twig', [
            'parameters' => $parameters,
            'counterparty' => $counterparty,
            'contracts' => $contracts,
            'issues' => $this->issuesOf($contracts),
        ]));
    }

    /** An issue knows its contract and not the counterparty, so only those of the contracts on the page are found. */
    private function issuesOf(ObjectPage $contracts): ObjectPage
    {
        $ids = array_map(static fn(StoredObject $contract): string => $contract->id, $contracts->objects);

        return $ids === []
            ? new ObjectPage([], null)
            : $this->store->page(ObjectType::Issue, self::ISSUES, new Filter()->in('contract', $ids), '-happened_on');
    }
}
