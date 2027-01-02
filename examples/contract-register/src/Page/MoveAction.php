<?php

declare(strict_types=1);

namespace ContractRegister\Page;

use ContractRegister\Form\Handover;
use ContractRegister\Store\BeingChanged;
use ContractRegister\Store\ObjectType;
use ContractRegister\Store\StoredObject;
use ContractRegister\Store\StoreReader;
use ContractRegister\Store\StoreRefused;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/** Hands a counterparty over. Whatever breaks it off, the page says what has gone, and sending it again goes on. */
#[AsController]
final readonly class MoveAction
{
    public function __construct(private StoreReader $store, private Handover $handover, private HandoverPage $page, private UrlGeneratorInterface $urls) {}

    #[Route('/counterparties/{id}/handover', name: 'move', requirements: ['id' => Requirement::UUID_V7], methods: ['POST'])]
    public function __invoke(string $id, Request $request): Response
    {
        $caller = Writer::needed($request);
        $unit = $request->request->getString('unit');
        $contact = $request->request->getString('contact');
        $counterparty = $this->store->one(ObjectType::Counterparty, $id, '*');
        $revision = $request->request->getInt('revision');

        // The form was sent twice.
        if ($revision !== $counterparty->revision && $unit === $counterparty->text('unit') && $contact === $counterparty->text('contact')) {
            return $this->card($id);
        }

        $reasons = $this->reasonsAgainst($counterparty, $revision, $unit, $contact);

        if ($reasons !== []) {
            return $this->page->show($counterparty, $unit, $contact, $reasons, status: Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $moved = 0;

        try {
            foreach ($this->handover->carryOut($counterparty, $unit, $contact, $caller) as $contracts) {
                $moved += $contracts;
            }
        } catch (StoreRefused|BeingChanged|TransportExceptionInterface $refusal) {
            try {
                return $this->page->show($this->store->one(ObjectType::Counterparty, $id, '*'), $unit, $contact, self::said($refusal), $moved, Response::HTTP_CONFLICT);
            } catch (StoreRefused|TransportExceptionInterface) {
                return $this->page->showWithoutTheStore($counterparty, $moved);
            }
        }

        return $this->card($id);
    }

    private function card(string $id): Response
    {
        return new RedirectResponse($this->urls->generate('counterparty', ['id' => $id]), Response::HTTP_SEE_OTHER);
    }

    /** @return list<string> */
    private function reasonsAgainst(StoredObject $counterparty, int $revision, string $unit, string $contact): array
    {
        $employee = $this->store->some(ObjectType::Employee, [$contact], 'unit')[$contact] ?? null;

        return array_values(array_filter([
            $revision === $counterparty->revision ? null : 'Somebody changed the counterparty since you looked. Look at it again before you decide.',
            $unit === '' ? 'Say which unit it goes to.' : null,
            $unit === $counterparty->text('unit') ? 'It is with this unit already.' : null,
            $contact !== '' && $employee?->text('unit') !== $unit ? 'The contact has to be somebody of the new unit.' : null,
        ]));
    }

    /** @return list<string> */
    private static function said(StoreRefused|BeingChanged|TransportExceptionInterface $refusal): array
    {
        return match (true) {
            $refusal instanceof BeingChanged => [$refusal->getMessage()],
            $refusal instanceof TransportExceptionInterface => ['The store did not answer in time. The last contracts may have gone all the same: below is where they are now.'],
            $refusal->reasons() === [] => [\sprintf('The store answered with %d.', $refusal->status)],
            $refusal->has('object.unexpected_revision') => ['Somebody changed it, or one of the contracts, meanwhile.'],
            // A thousand contracts can be refused for one and the same reason.
            default => \array_slice(array_values(array_unique($refusal->reasons())), 0, 10),
        };
    }
}
