<?php

declare(strict_types=1);

namespace ContractRegister\Page;

use ContractRegister\Store\ObjectId;
use ContractRegister\Store\StoreRefused;
use ContractRegister\Store\StoreWriter;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\Requirement\Requirement;

#[AsController]
final readonly class RemoveAction
{
    public function __construct(private StoreWriter $store, private RemovalPage $page, private UrlGeneratorInterface $urls) {}

    #[Route('/{section}/{id}/{removal}', name: 'remove', requirements: ['section' => Section::PATTERN, 'id' => Requirement::UUID_V7, 'removal' => Removal::PATTERN], methods: ['POST'])]
    public function __invoke(Section $section, string $id, Removal $removal, Request $request): Response
    {
        $what = [$section->type(), new ObjectId($id), $request->request->getInt('revision'), Writer::needed($request)];

        try {
            match ($removal) {
                Removal::Delete => $this->store->delete(...$what),
                Removal::Erase => $this->store->erase(...$what),
            };
        } catch (StoreRefused $refusal) {
            return match ($refusal->status) {
                Response::HTTP_PRECONDITION_FAILED => $this->page->show($section, $id, $removal, ['Somebody changed it since you looked. Look at it again before you decide.'], status: Response::HTTP_CONFLICT),
                Response::HTTP_CONFLICT => $this->page->show($section, $id, $removal, $refusal->referrers() === [] ? $refusal->reasons() : ['The store refused it.'], $refusal->referrers(), Response::HTTP_CONFLICT),
                default => throw $refusal,
            };
        }

        return new RedirectResponse($this->urls->generate('history', ['section' => $section->value, 'id' => $id]), Response::HTTP_SEE_OTHER);
    }
}
