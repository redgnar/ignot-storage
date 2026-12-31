<?php

declare(strict_types=1);

namespace ContractRegister\Page;

use ContractRegister\Form\Choices;
use ContractRegister\Form\FormValues;
use ContractRegister\Form\Names;
use ContractRegister\Register\ContractShape;
use ContractRegister\Store\Mask;
use ContractRegister\Store\ObjectType;
use ContractRegister\Store\ShownTypes;
use ContractRegister\Store\StoreReader;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

final readonly class RevisionPage
{
    public function __construct(private StoreReader $store, private Choices $choices, private Names $names, private ShownTypes $shown, private Environment $twig) {}

    /** @param list<string> $reasons why it was not restored */
    public function show(Section $section, string $id, int $number, array $reasons = [], int $status = Response::HTTP_OK): Response
    {
        $subject = Subject::read($this->store, $section, $id);
        $revision = $this->store->revision($section->type(), $id, $number);
        $then = FormValues::stored($revision->content ?? []);
        $now = FormValues::stored($subject->current->content ?? []);
        $rows = [];

        foreach (array_keys(($revision->content ?? []) + $now->fields) as $field) {
            $values = [$then->document()[$field] ?? null, $now->document()[$field] ?? null];
            $rows[$field] = ['then' => $values[0], 'now' => $values[1], 'differs' => serialize($values[0]) !== serialize($values[1]), 'masked' => Mask::isIn($values)];
        }

        // A revision opens no reference, so the names are asked for beside it.
        $choices = $this->choices->of($section->type(), $then, $now);

        return new Response($this->twig->render('revision.html.twig', [
            'subject' => $subject,
            'revision' => $revision,
            'rows' => $rows,
            'other_fields' => $section === Section::Contracts && $then->fitting(ContractShape::of($this->shown->of(ObjectType::Contract)))->fields !== $then->fields,
            'names' => Choices::names($choices),
            'writers' => $this->names->ofWriters($revision->changed),
            'reasons' => $reasons,
        ]), $status);
    }
}
