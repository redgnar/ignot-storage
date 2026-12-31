<?php

declare(strict_types=1);

namespace ContractRegister\Page;

use ContractRegister\Store\Filter;
use ContractRegister\Store\ObjectPage;
use ContractRegister\Store\ObjectType;
use ContractRegister\Store\ShownTypes;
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
    private const int CONTRACTS = 20;

    public function __construct(private StoreReader $store, private ShownTypes $shown, private Lists $lists, private Environment $twig) {}

    #[Route('/counterparties/{id}', name: 'counterparty', requirements: ['id' => Requirement::UUID_V7], defaults: ['section' => 'counterparties'], methods: ['GET'])]
    public function __invoke(string $id, Request $request): Response
    {
        $parameters = ListParameters::of($request);
        $relations = $this->shown->of(ObjectType::Counterparty)->select(\sprintf('relations{kind,since,%s}', $this->lists->counterparty('other')));
        $addresses = $this->shown->of(ObjectType::CounterpartyAddress)->isThere() ? 'counterparty_address{kind,street,postal_code,city}' : '';
        $select = array_filter(['*', 'unit{name}', \sprintf('contact{%s}', $this->lists->employee()), $relations, $addresses], static fn(string $part): bool => $part !== '');
        $counterparty = $this->store->one(ObjectType::Counterparty, $id, implode(',', $select));
        $contracts = $this->lists->contracts(new Filter()->equal('counterparty', $id), '-starts_on', $parameters->get('cursor'), self::CONTRACTS);

        return new Response($this->twig->render('counterparty.html.twig', [
            'parameters' => $parameters,
            'counterparty' => $counterparty,
            'contracts' => $contracts,
            'issues' => $this->issuesOf($contracts),
        ]));
    }

    /** An issue knows its contract and not the counterparty, so only those of the contracts on the page are found. */
    private function issuesOf(ObjectPage $contracts): ?ObjectPage
    {
        $ids = array_map(static fn(StoredObject $contract): string => $contract->id, $contracts->objects);

        return $ids === []
            ? new ObjectPage([], null)
            : $this->lists->issues(new Filter()->in('contract', $ids));
    }
}
