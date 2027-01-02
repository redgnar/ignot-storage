<?php

declare(strict_types=1);

namespace ContractRegister\Page;

use ContractRegister\Form\FormValues;
use ContractRegister\Form\Names;
use ContractRegister\Form\Rules;
use ContractRegister\Form\TakenNumber;
use ContractRegister\Register\ContractShape;
use ContractRegister\Store\Finding;
use ContractRegister\Store\LeftOut;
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
use Twig\Environment;

#[AsController]
final readonly class RestoreAction
{
    /** Of each reason. Every one is a request. */
    private const int NAMED = 10;

    public function __construct(private StoreReader $reader, private StoreWriter $store, private Rules $rules, private TakenNumber $taken, private Names $names, private ShownTypes $shown, private RevisionPage $page, private Environment $twig, private UrlGeneratorInterface $urls) {}

    #[Route('/{section}/{id}/history/{number}', name: 'restore', requirements: ['section' => Section::PATTERN, 'id' => Requirement::UUID_V7, 'number' => RevisionAction::NUMBER], methods: ['POST'])]
    public function __invoke(Section $section, string $id, int $number, Request $request): Response
    {
        $caller = Writer::needed($request);
        $content = $this->reader->revision($section->type(), $id, $number)->content;
        $findings = $content === null ? [] : $this->rules->findings($section->type(), FormValues::stored($content)->fitting(ContractShape::of($this->shown->of(ObjectType::Contract))));

        if ($findings !== []) {
            return $this->page->show($section, $id, $number, self::said($findings), Response::HTTP_CONFLICT);
        }

        try {
            $restored = $this->store->restore($section->type(), new ObjectId($id), $number, $request->request->getString('with') === 'deleted', $request->request->getInt('revision'), $caller);
        } catch (StoreRefused $refusal) {
            return match ($refusal->status) {
                Response::HTTP_PRECONDITION_FAILED => $this->page->show($section, $id, $number, ['Somebody changed it since you looked. What is there now is in the table.'], Response::HTTP_CONFLICT),
                Response::HTTP_CONFLICT => $this->page->show($section, $id, $number, $refusal->findings() === [] ? $refusal->reasons() : self::said($this->taken->named($refusal->findings())), Response::HTTP_CONFLICT),
                default => throw $refusal,
            };
        }

        if ($restored->leftOut !== []) {
            return new Response($this->twig->render('restored.html.twig', [
                'subject' => Subject::read($this->reader, $section, $id),
                'restored' => $restored,
                'names' => array_map(fn(LeftOut $one): array => $one->type === null ? [] : $this->names->of($one->type, \array_slice($one->ids, 0, self::NAMED)), $restored->leftOut),
            ]));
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
