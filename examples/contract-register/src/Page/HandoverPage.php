<?php

declare(strict_types=1);

namespace ContractRegister\Page;

use ContractRegister\Form\Choices;
use ContractRegister\Form\Names;
use ContractRegister\Store\Filter;
use ContractRegister\Store\ObjectType;
use ContractRegister\Store\StoredObject;
use ContractRegister\Store\StoreReader;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

/** What a handover would move, and what it has moved when it was broken off. */
final readonly class HandoverPage
{
    public function __construct(private StoreReader $store, private UnitTree $units, private Choices $choices, private Names $names, private Environment $twig) {}

    /**
     * @param list<string> $reasons why nothing or not everything was moved
     * @param int|null $moved how many contracts went before it was broken off, null when it was not begun
     */
    public function show(StoredObject $counterparty, string $unit = '', string $contact = '', array $reasons = [], ?int $moved = null, int $status = Response::HTTP_OK): Response
    {
        $former = $counterparty->text('contact');
        $units = $this->units->choices();

        return new Response($this->twig->render('handover.html.twig', [
            'counterparty' => $counterparty,
            'name' => Names::name(ObjectType::Counterparty, $counterparty->content),
            'units' => $units,
            'unit_names' => UnitTree::names($units),
            'employees' => $this->choices->employees(),
            'former_contact' => $this->names->of(ObjectType::Employee, [$former])[$former] ?? '',
            'contracts' => $this->contracts($counterparty->id),
            'unit' => $unit,
            'contact' => $contact,
            'reasons' => $reasons,
            'moved' => $moved,
        ]), $status);
    }

    public function showWithoutTheStore(StoredObject $counterparty, int $moved): Response
    {
        return new Response($this->twig->render('refused.html.twig', ['status' => Response::HTTP_SERVICE_UNAVAILABLE, 'reasons' => [
            'The store does not answer any more.',
            \sprintf('Contracts of %s that have gone to the new unit for certain: %d. They stay there, and the next ones may have gone as well.', Names::name(ObjectType::Counterparty, $counterparty->content), $moved),
        ]]), Response::HTTP_SERVICE_UNAVAILABLE);
    }

    /** @return array<string, int> how many there are, by the id of their unit */
    private function contracts(string $counterparty): array
    {
        $contracts = [];
        $cursor = '';

        do {
            $page = $this->store->page(ObjectType::Contract, 'unit', new Filter()->equal('counterparty', $counterparty), cursor: $cursor, limit: 100);

            foreach ($page->objects as $contract) {
                $contracts[$contract->text('unit')] = ($contracts[$contract->text('unit')] ?? 0) + 1;
            }

            $cursor = $page->next ?? '';
        } while ($cursor !== '');

        return $contracts;
    }
}
