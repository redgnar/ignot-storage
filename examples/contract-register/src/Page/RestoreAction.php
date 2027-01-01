<?php

declare(strict_types=1);

namespace ContractRegister\Page;

use ContractRegister\Form\FormValues;
use ContractRegister\Form\Rules;
use ContractRegister\Register\ContractShape;
use ContractRegister\Store\Finding;
use ContractRegister\Store\ObjectId;
use ContractRegister\Store\ObjectType;
use ContractRegister\Store\ShownTypes;
use ContractRegister\Store\StoreReader;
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
    public function __construct(private StoreReader $reader, private StoreWriter $store, private Rules $rules, private ShownTypes $shown, private RevisionPage $page, private UrlGeneratorInterface $urls) {}

    #[Route('/{section}/{id}/history/{number}', name: 'restore', requirements: ['section' => Section::PATTERN, 'id' => Requirement::UUID_V7, 'number' => RevisionAction::NUMBER], methods: ['POST'])]
    public function __invoke(Section $section, string $id, int $number, Request $request): Response
    {
        $caller = Writer::needed($request);
        $content = $this->reader->revision($section->type(), $id, $number)->content;
        $findings = $content === null ? [] : $this->rules->findings($section->type(), $id, FormValues::stored($content)->fitting(ContractShape::of($this->shown->of(ObjectType::Contract))));

        if ($findings !== []) {
            return $this->page->show($section, $id, $number, self::said($findings), Response::HTTP_CONFLICT);
        }

        try {
            $this->store->restore($section->type(), new ObjectId($id), $number, $request->request->getInt('revision'), $caller);
        } catch (StoreRefused $refusal) {
            return match ($refusal->status) {
                Response::HTTP_PRECONDITION_FAILED => $this->page->show($section, $id, $number, ['Somebody changed it since you looked. What is there now is in the table.'], Response::HTTP_CONFLICT),
                Response::HTTP_CONFLICT => $this->page->show($section, $id, $number, $refusal->findings() === [] ? $refusal->reasons() : self::said($refusal->findings()), Response::HTTP_CONFLICT),
                default => throw $refusal,
            };
        }

        return new RedirectResponse($this->urls->generate($section->type()->value, ['id' => $id]), Response::HTTP_SEE_OTHER);
    }

    /**
     * @param list<Finding> $findings
     *
     * @return list<string>
     */
    private static function said(array $findings): array
    {
        return array_map(static fn(Finding $finding): string => ucfirst($finding->place()) . ': ' . $finding->message, $findings);
    }
}
