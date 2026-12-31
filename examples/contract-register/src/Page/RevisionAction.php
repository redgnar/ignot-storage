<?php

declare(strict_types=1);

namespace ContractRegister\Page;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

#[AsController]
final readonly class RevisionAction
{
    public const string NUMBER = '[1-9]\d{0,8}';

    public function __construct(private RevisionPage $page) {}

    #[Route('/{section}/{id}/history/{number}', name: 'revision', requirements: ['section' => Section::PATTERN, 'id' => Requirement::UUID_V7, 'number' => self::NUMBER], methods: ['GET'])]
    public function __invoke(Section $section, string $id, int $number): Response
    {
        return $this->page->show($section, $id, $number);
    }
}
