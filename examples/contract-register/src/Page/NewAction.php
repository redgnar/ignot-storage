<?php

declare(strict_types=1);

namespace ContractRegister\Page;

use ContractRegister\Form\FormValues;
use ContractRegister\Store\Migrations;
use ContractRegister\Store\ObjectId;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/** The id is made here and not when the form arrives, so a form that is sent twice makes one object. */
#[AsController]
final readonly class NewAction
{
    public function __construct(private FormPage $page, private Migrations $migrations) {}

    #[Route('/{section}/new', name: 'new', requirements: ['section' => Section::PATTERN], methods: ['GET'])]
    public function __invoke(Section $section, Request $request): Response
    {
        Writer::needed($request);
        $values = FormValues::stored($section === Section::Contracts ? ['counterparty' => ListParameters::of($request)->get('counterparty')] : []);

        return $this->page->show($section, ObjectId::new()->value, 0, $values, notice: $this->migrations->isOpen($section->type()) ? 'being changed' : '');
    }
}
