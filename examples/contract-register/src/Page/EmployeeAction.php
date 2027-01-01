<?php

declare(strict_types=1);

namespace ContractRegister\Page;

use ContractRegister\Form\Choices;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;

#[AsController]
final readonly class EmployeeAction
{
    public function __construct(private Choices $choices, private Environment $twig) {}

    #[Route('/employee', name: 'employee', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        return new Response($this->twig->render('employee.html.twig', [
            'employees' => $this->choices->employees(),
            'back' => ListParameters::of($request)->get('back', '/'),
        ]));
    }
}
