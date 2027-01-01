<?php

declare(strict_types=1);

namespace ContractRegister\Form;

use ContractRegister\Store\Caller;
use ContractRegister\Store\Decided;
use ContractRegister\Store\Filter;
use ContractRegister\Store\NewObject;
use ContractRegister\Store\ObjectId;
use ContractRegister\Store\ObjectType;
use ContractRegister\Store\StoredObject;
use ContractRegister\Store\StoreReader;
use ContractRegister\Store\StoreWriter;

/** A counterparty goes to another unit with the contracts of its own unit. Contracts of others stay with them. */
final readonly class Handover
{
    /** As many as the store writes together. */
    private const int AT_ONCE = 1000;
    private const int ON_A_PAGE = 100;

    public function __construct(private StoreReader $reader, private StoreWriter $writer) {}

    /**
     * The counterparty goes last. So until all is done it is still in its unit, and doing it again goes on with the contracts that are left.
     *
     * @return iterable<int> how many contracts went, after each part that is saved
     */
    public function carryOut(StoredObject $counterparty, string $unit, string $contact, Caller $caller): iterable
    {
        do {
            $contracts = $this->nextContracts($counterparty);
            $isLast = \count($contracts) < self::AT_ONCE;
            $writes = array_map(static fn(StoredObject $one): Decided => self::moved(ObjectType::Contract, $one, ['unit' => $unit]), $contracts);

            if ($isLast) {
                $writes[] = self::moved(ObjectType::Counterparty, $counterparty, ['unit' => $unit, 'contact' => $contact === '' ? null : $contact]);
            }

            $this->writer->saveTogether($caller, ...$writes);

            yield \count($contracts);
        } while (!$isLast);
    }

    /** @return list<StoredObject> */
    private function nextContracts(StoredObject $counterparty): array
    {
        $contracts = [];
        $cursor = '';

        do {
            $page = $this->reader->page(ObjectType::Contract, '*', new Filter()->equal('counterparty', $counterparty->id)->equal('unit', $counterparty->text('unit')), cursor: $cursor, limit: self::ON_A_PAGE);
            $contracts = [...$contracts, ...$page->objects];
            $cursor = $page->next ?? '';
        } while ($cursor !== '' && \count($contracts) < self::AT_ONCE);

        return $contracts;
    }

    /** @param array<string, string|null> $changes */
    private static function moved(ObjectType $type, StoredObject $object, array $changes): Decided
    {
        return new Decided(new NewObject($type, new ObjectId($object->id), $changes + $object->content), $object->revision);
    }
}
