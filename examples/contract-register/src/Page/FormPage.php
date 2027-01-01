<?php

declare(strict_types=1);

namespace ContractRegister\Page;

use ContractRegister\Form\Choices;
use ContractRegister\Form\Conflict;
use ContractRegister\Form\FormValues;
use ContractRegister\Form\Names;
use ContractRegister\Store\Finding;
use ContractRegister\Store\ShownTypes;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

final readonly class FormPage
{
    public function __construct(private Choices $choices, private Names $names, private ShownTypes $shown, private Environment $twig) {}

    /**
     * @param int $revision the one the values were read from, 0 for a new object
     * @param list<Finding> $findings
     * @param array<int, array<string, string>> $found names by the ids, to choose from in the rows of relations
     * @param string $notice "nobody" when it is not known who writes, "deleted" when the object is gone
     */
    public function show(Section $section, string $id, int $revision, FormValues $values, array $findings = [], array $found = [], ?Conflict $conflict = null, string $notice = '', int $status = Response::HTTP_OK): Response
    {
        $choices = $conflict === null
            ? $this->choices->of($section->type(), $values)
            : $this->choices->of($section->type(), $values, $conflict->before, $conflict->theirs);
        $messages = [];

        foreach ($findings as $finding) {
            $messages[$finding->pointer][] = $finding->message;
        }

        return new Response($this->twig->render($section->type()->value . '_form.html.twig', [
            'section' => $section,
            'shown' => $this->shown->of($section->type()),
            'id' => $id,
            'revision' => $revision,
            'values' => $values->fields,
            'findings' => $findings,
            'messages' => $messages,
            'found' => $found,
            'conflict' => $conflict,
            'writers' => $conflict === null ? [] : $this->names->ofWriters($conflict->current->changed),
            'notice' => $notice,
            'names' => Choices::names($choices),
            ...$choices,
        ]), $status);
    }
}
