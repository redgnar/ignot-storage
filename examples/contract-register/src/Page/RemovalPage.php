<?php

declare(strict_types=1);

namespace ContractRegister\Page;

use ContractRegister\Form\Names;
use ContractRegister\Store\Referrers;
use ContractRegister\Store\StoreReader;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

/** What a deletion or an erasure would do, and the question whether to do it. */
final readonly class RemovalPage
{
    public function __construct(private StoreReader $store, private Names $names, private Environment $twig) {}

    /**
     * @param list<string> $reasons why it was not done
     * @param list<Referrers> $keptBy what the store named when it refused
     */
    public function show(Section $section, string $id, Removal $removal, array $reasons = [], array $keptBy = [], int $status = Response::HTTP_OK): Response
    {
        $subject = Subject::read($this->store, $section, $id);
        $referrers = $subject->current === null ? [] : $this->store->referrers($section->type(), $id);
        $with = static fn(string $onDelete): array => array_values(array_filter($referrers, static fn(Referrers $one): bool => $one->onDelete === $onDelete));

        return new Response($this->twig->render('removal.html.twig', [
            'subject' => $subject,
            'removal' => $removal,
            'reasons' => $reasons,
            'kept_by' => $this->named($keptBy === [] ? $with('refuse') : $keptBy),
            'go_along' => $this->named($with('cascade')),
            'lose_it' => $this->named($with('clear')),
        ]), $status);
    }

    /**
     * @param list<Referrers> $referrers
     *
     * @return list<array{type: string, names: array<string, string>}>
     */
    private function named(array $referrers): array
    {
        return array_map(fn(Referrers $one): array => ['type' => $one->type->value, 'names' => $this->names->of($one->type, $one->ids)], $referrers);
    }
}
