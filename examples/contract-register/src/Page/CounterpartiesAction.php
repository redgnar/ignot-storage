<?php

declare(strict_types=1);

namespace ContractRegister\Page;

use ContractRegister\Store\Filter;
use ContractRegister\Store\ObjectType;
use ContractRegister\Store\ShownTypes;
use ContractRegister\Store\StoreReader;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;

#[AsController]
final readonly class CounterpartiesAction
{
    public function __construct(private StoreReader $store, private ShownTypes $shown, private UnitTree $units, private Environment $twig) {}

    #[Route('/', name: 'counterparties', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $parameters = ListParameters::of($request);
        $shown = $this->shown->of(ObjectType::Counterparty);
        $byName = $shown->comparable('name');

        // What was chosen with another profile can still be in the address, and a cursor belongs to its order.
        $parameters = $parameters->without(
            ...$shown->searchable('name') ? [] : ['name'],
            ...!$byName && ltrim($parameters->get('sort'), '-') === 'name' ? ['sort', 'cursor'] : [],
        );

        $sort = $parameters->get('sort', $byName ? 'name' : 'known_since');
        $filter = new Filter()
            ->contains('name', $parameters->get('name'))
            ->equal('kind', $parameters->get('kind'))
            ->equal('unit', $parameters->get('unit'))
            ->equal('tags', $parameters->get('tag'));

        return new Response($this->twig->render('counterparties.html.twig', [
            'parameters' => $parameters,
            'shown' => $shown,
            'sort' => $sort,
            'units' => $this->units->choices(),
            'page' => $this->store->page(ObjectType::Counterparty, $shown->select('name', 'first_name', 'kind', 'known_since', 'tags', 'unit{name}'), $filter, $sort, $parameters->get('cursor')),
        ]));
    }
}
