<?php

declare(strict_types=1);

namespace ContractRegister\Page;

use ContractRegister\Form\Conflict;
use ContractRegister\Form\FormValues;
use ContractRegister\Form\OtherCounterparties;
use ContractRegister\Form\Rules;
use ContractRegister\Form\TakenNumber;
use ContractRegister\Register\ContractShape;
use ContractRegister\Store\BeingChanged;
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

/** Whatever keeps a form from being saved, it comes back with what was typed. */
#[AsController]
final readonly class SaveAction
{
    public function __construct(
        private StoreReader $store,
        private StoreWriter $writer,
        private Rules $rules,
        private TakenNumber $taken,
        private FormPage $page,
        private ShownTypes $shown,
        private UrlGeneratorInterface $urls,
    ) {}

    #[Route('/{section}/{id}/edit', name: 'save', requirements: ['section' => Section::PATTERN, 'id' => Requirement::UUID_V7], defaults: ChosenReader::FOR_THE_PAGES, methods: ['POST'])]
    public function __invoke(Section $section, string $id, Request $request): Response
    {
        $caller = Writer::of($request);
        $values = FormValues::typed($request);
        $revision = $request->request->getInt('revision');

        if ($caller === null) {
            return $this->page->show($section, $id, $revision, $values, notice: 'nobody', status: Response::HTTP_FORBIDDEN);
        }

        $fitting = $this->fitting($section, $values);

        if ($fitting->fields !== $values->fields) {
            return $this->page->show($section, $id, $revision, $fitting, notice: 'changed', status: Response::HTTP_CONFLICT);
        }

        $others = OtherCounterparties::askedFor($values, $this->store);
        $findings = [...$others->findings, ...$this->rules->findings($section->type(), $values)];

        if ($findings !== []) {
            return $this->page->show($section, $id, $revision, $others->values, $findings, $others->found, status: Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $this->writer->save($section->type(), new ObjectId($id), $values->document(), $revision, $caller);
        } catch (BeingChanged) {
            return $this->page->show($section, $id, $revision, $values, notice: 'being changed', status: Response::HTTP_CONFLICT);
        } catch (StoreRefused $refusal) {
            return match ($refusal->status) {
                Response::HTTP_UNPROCESSABLE_ENTITY => $this->page->show($section, $id, $revision, $values, $refusal->findings(), status: $refusal->status),
                Response::HTTP_CONFLICT => $refusal->findings() === [] ? throw $refusal : $this->page->show($section, $id, $revision, $values, $this->taken->named($refusal->findings()), status: $refusal->status),
                Response::HTTP_GONE => $this->page->show($section, $id, $revision, $values, notice: 'deleted', status: $refusal->status),
                Response::HTTP_PRECONDITION_FAILED => $this->somebodyWasFaster($section, $id, $revision, $values),
                default => throw $refusal,
            };
        }

        return new RedirectResponse($this->urls->generate($section->type()->value, ['id' => $id]), Response::HTTP_SEE_OTHER);
    }

    /** The form comes back at the revision it is shown with, so saving it again is a decision made with their change in sight. */
    /** What was typed or written before the fields of the type changed, in those of now. */
    private function fitting(Section $section, FormValues $values): FormValues
    {
        return $section === Section::Contracts ? $values->fitting(ContractShape::of($this->shown->of(ObjectType::Contract))) : $values;
    }

    private function somebodyWasFaster(Section $section, string $id, int $revision, FormValues $values): Response
    {
        $current = $this->store->one($section->type(), $id, '*');
        $before = $revision > 0 && $revision < $current->revision ? $this->store->revision($section->type(), $id, $revision)->content : null;
        $conflict = Conflict::between($this->fitting($section, FormValues::stored($before ?? [])), $current, $values);

        return $this->page->show($section, $id, $current->revision, $conflict->values, conflict: $conflict, status: Response::HTTP_CONFLICT);
    }
}
