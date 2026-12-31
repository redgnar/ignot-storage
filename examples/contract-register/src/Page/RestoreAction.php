<?php

declare(strict_types=1);

namespace ContractRegister\Page;

use ContractRegister\Store\Finding;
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
final readonly class RestoreAction
{
    public function __construct(private StoreWriter $store, private RevisionPage $page, private UrlGeneratorInterface $urls) {}

    #[Route('/{section}/{id}/history/{number}', name: 'restore', requirements: ['section' => Section::PATTERN, 'id' => Requirement::UUID_V7, 'number' => RevisionAction::NUMBER], methods: ['POST'])]
    public function __invoke(Section $section, string $id, int $number, Request $request): Response
    {
        try {
            $this->store->restore($section->type(), new ObjectId($id), $number, $request->request->getInt('revision'), Writer::needed($request));
        } catch (StoreRefused $refusal) {
            return match ($refusal->status) {
                Response::HTTP_PRECONDITION_FAILED => $this->page->show($section, $id, $number, ['Somebody changed it since you looked. What is there now is in the table.'], Response::HTTP_CONFLICT),
                Response::HTTP_CONFLICT => $this->page->show($section, $id, $number, self::reasons($refusal), Response::HTTP_CONFLICT),
                default => throw $refusal,
            };
        }

        return new RedirectResponse($this->urls->generate($section->type()->value, ['id' => $id]), Response::HTTP_SEE_OTHER);
    }

    /** @return list<string> */
    private static function reasons(StoreRefused $refusal): array
    {
        $findings = array_map(static fn(Finding $finding): string => ucfirst($finding->place()) . ': ' . $finding->message, $refusal->findings());

        return $findings === [] ? $refusal->reasons() : $findings;
    }
}
