<?php

declare(strict_types=1);

namespace ContractRegister\Page;

use ContractRegister\Store\Filter;
use ContractRegister\Store\ObjectType;
use ContractRegister\Store\StoreReader;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;

#[AsController]
final readonly class ContractsAction
{
    public const string SELECT = 'number,status,starts_on,ends_on,yearly_value,unit{name},category{name},counterparty{name,first_name}';

    public function __construct(private StoreReader $store, private UnitTree $units, private Environment $twig) {}

    #[Route('/contracts', name: 'contracts', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $parameters = ListParameters::of($request);
        $filter = new Filter()
            ->equal('number', $parameters->get('number'))
            ->equal('unit', $parameters->get('unit'))
            ->equal('status', $parameters->get('status'))
            ->atMost('ends_on', $parameters->get('ends_until'));

        return new Response($this->twig->render('contracts.html.twig', [
            'parameters' => $parameters,
            'units' => $this->units->choices(),
            'page' => $this->store->page(ObjectType::Contract, self::SELECT, $filter, $parameters->get('sort', 'ends_on'), $parameters->get('cursor')),
        ]));
    }
}
