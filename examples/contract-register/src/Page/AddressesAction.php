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

/** A filter does not reach the addresses of a counterparty, so whoever looks for a city gets a list of addresses. */
#[AsController]
final readonly class AddressesAction
{
    public function __construct(private StoreReader $store, private Environment $twig) {}

    #[Route('/addresses', name: 'addresses', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $parameters = ListParameters::of($request);
        $filter = new Filter()->beginsWith('city', $parameters->get('city'))->beginsWith('postal_code', $parameters->get('postal_code'));

        return new Response($this->twig->render('addresses.html.twig', [
            'parameters' => $parameters,
            'page' => $this->store->page(ObjectType::CounterpartyAddress, 'kind,street,postal_code,city,counterparty{name,first_name}', $filter, $parameters->get('sort', 'city'), $parameters->get('cursor')),
        ]));
    }
}
