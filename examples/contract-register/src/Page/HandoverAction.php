<?php

declare(strict_types=1);

namespace ContractRegister\Page;

use ContractRegister\Store\ObjectType;
use ContractRegister\Store\StoreReader;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

#[AsController]
final readonly class HandoverAction
{
    public function __construct(private StoreReader $store, private HandoverPage $page) {}

    #[Route('/counterparties/{id}/handover', name: 'handover', requirements: ['id' => Requirement::UUID_V7], methods: ['GET'])]
    public function __invoke(string $id, Request $request): Response
    {
        Writer::needed($request);

        return $this->page->show($this->store->one(ObjectType::Counterparty, $id, '*'));
    }
}
