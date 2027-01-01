<?php

declare(strict_types=1);

namespace ContractRegister\Page;

use ContractRegister\Store\Filter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;

#[AsController]
final readonly class ContractsAction
{
    public function __construct(private Lists $lists, private UnitTree $units, private Environment $twig) {}

    #[Route('/contracts', name: 'contracts', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $parameters = ListParameters::of($request);
        $contract = $this->lists->contract();
        $order = $parameters->get('sort', 'ends_on');
        // An address from before a change of the type names the field as it was.
        $sort = ($order[0] === '-' ? '-' : '') . $contract->field(ltrim($order, '-'));
        $filter = new Filter()
            ->equal('number', $parameters->get('number'))
            ->equal('unit', $parameters->get('unit'))
            ->equal('status', $parameters->get('status'))
            ->atMost($contract->field('ends_on'), $parameters->get('ends_until'));

        return new Response($this->twig->render('contracts.html.twig', [
            'parameters' => $parameters,
            'sort' => $sort,
            'until' => $contract->field('ends_on'),
            'units' => $this->units->choices(),
            'page' => $this->lists->contracts($filter, $sort, $parameters->get('cursor')),
        ]));
    }
}
