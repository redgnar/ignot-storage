<?php

declare(strict_types=1);

namespace ContractRegister\Page;

use ContractRegister\Form\FormValues;
use ContractRegister\Store\Migrations;
use ContractRegister\Store\StoreReader;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

#[AsController]
final readonly class EditAction
{
    public function __construct(private StoreReader $store, private FormPage $page, private Migrations $migrations) {}

    #[Route('/{section}/{id}/edit', name: 'edit', requirements: ['section' => Section::PATTERN, 'id' => Requirement::UUID_V7], methods: ['GET'])]
    public function __invoke(Section $section, string $id, Request $request): Response
    {
        Writer::needed($request);
        $object = $this->store->one($section->type(), $id, '*');

        return $this->page->show($section, $id, $object->revision, FormValues::stored($object->content), notice: $this->migrations->isOpen($section->type()) ? 'being changed' : '');
    }
}
