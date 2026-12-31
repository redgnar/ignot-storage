<?php

declare(strict_types=1);

namespace ContractRegister\Page;

use ContractRegister\Form\Conflict;
use ContractRegister\Form\ContractRules;
use ContractRegister\Form\CounterpartyRules;
use ContractRegister\Form\FormValues;
use ContractRegister\Form\OtherCounterparties;
use ContractRegister\Store\ObjectId;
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

/** Whatever keeps a form from being saved, it comes back with what was typed. */
#[AsController]
final readonly class SaveAction
{
    public function __construct(
        private StoreReader $store,
        private StoreWriter $writer,
        private ContractRules $contractRules,
        private FormPage $page,
        private UrlGeneratorInterface $urls,
    ) {}

    #[Route('/{section}/{id}/edit', name: 'save', requirements: ['section' => Section::PATTERN, 'id' => Requirement::UUID_V7], methods: ['POST'])]
    public function __invoke(Section $section, string $id, Request $request): Response
    {
        $values = FormValues::typed($request);
        $revision = $request->request->getInt('revision');
        $caller = Writer::of($request);

        if ($caller === null) {
            return $this->page->show($section, $id, $revision, $values, notice: 'nobody', status: Response::HTTP_FORBIDDEN);
        }

        $others = OtherCounterparties::askedFor($values, $this->store);
        $findings = [...$others->findings, ...$section === Section::Contracts ? $this->contractRules->findings($id, $values) : CounterpartyRules::findings($values)];

        if ($findings !== []) {
            return $this->page->show($section, $id, $revision, $others->values, $findings, $others->found, status: Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $this->writer->save($section->type(), new ObjectId($id), $values->document(), $revision, $caller);
        } catch (StoreRefused $refusal) {
            return match ($refusal->status) {
                Response::HTTP_UNPROCESSABLE_ENTITY => $this->page->show($section, $id, $revision, $values, $refusal->findings(), status: $refusal->status),
                Response::HTTP_GONE => $this->page->show($section, $id, $revision, $values, notice: 'deleted', status: $refusal->status),
                Response::HTTP_PRECONDITION_FAILED => $this->somebodyWasFaster($section, $id, $revision, $values),
                default => throw $refusal,
            };
        }

        return new RedirectResponse($this->urls->generate($section->type()->value, ['id' => $id]), Response::HTTP_SEE_OTHER);
    }

    /** The form comes back at the revision it is shown with, so saving it again is a decision made with their change in sight. */
    private function somebodyWasFaster(Section $section, string $id, int $revision, FormValues $values): Response
    {
        $current = $this->store->one($section->type(), $id, '*');
        $before = $revision > 0 && $revision < $current->revision ? $this->store->revision($section->type(), $id, $revision)->content : null;
        $conflict = Conflict::between($before ?? [], $current, $values);

        return $this->page->show($section, $id, $current->revision, $conflict->values, conflict: $conflict, status: Response::HTTP_CONFLICT);
    }
}
