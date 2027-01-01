<?php

declare(strict_types=1);

namespace ContractRegister\Form;

use ContractRegister\Register\ContractShape;
use ContractRegister\Store\Mask;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\Request;

/** The fields of an object as texts, without the empty ones, and with masks where only a page shows them. A row left empty is gone, so that the others have the numbers the store knows them by. */
final readonly class FormValues
{
    /** @param array<string, mixed> $fields */
    private function __construct(public array $fields = []) {}

    public static function typed(Request $request): self
    {
        $typed = $request->request->all('object');
        array_walk_recursive($typed, static function (mixed $value): void {
            if (!\is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
                throw new BadRequestException('A form is sent in UTF-8.');
            }
        });

        // A space nobody sees would make another number of it.
        if (\is_string($typed['number'] ?? null)) {
            $typed['number'] = mb_trim($typed['number'], " \t\u{A0}");
        }

        return self::of($typed);
    }

    /**
     * An entry of relations stays without its other counterparty once they are deleted, and the pages do not show it.
     *
     * @param array<string, mixed> $content
     */
    public static function stored(array $content): self
    {
        if (\is_array($content['relations'] ?? null)) {
            $content['relations'] = array_filter($content['relations'], static fn(mixed $relation): bool => \is_array($relation) && isset($relation['other']));
        }

        return self::of($content);
    }

    /** The value is taken as it is, so a row that is empty for the moment keeps its number. */
    public function with(string $field, mixed $value): self
    {
        return new self([$field => $value] + $this->fields);
    }

    public function text(string $field): string
    {
        $value = $this->fields[$field] ?? null;

        return \is_string($value) ? $value : '';
    }

    /** In the fields a contract has now, when they were typed or written before a change of the type. */
    public function fitting(ContractShape $shape): self
    {
        return self::of($shape->fit($this->fields));
    }

    /** @return array<mixed> the members of a structure, or the entries of a list */
    public function part(string $field): array
    {
        $value = $this->fields[$field] ?? null;

        return \is_array($value) ? $value : [];
    }

    /** @return array<string, mixed> what is sent to the store */
    public function document(): array
    {
        $document = $this->fields;
        $value = $this->text('yearly_value');
        $payment = $this->part('payment');

        if (preg_match('/^\d{1,15}(\.\d{1,15})?$/D', $value) === 1) {
            $document['yearly_value'] = (float) $value;
        }

        if (\is_string($payment['times_a_year'] ?? null) && preg_match('/^\d{1,9}$/D', $payment['times_a_year']) === 1) {
            $payment['times_a_year'] = (int) $payment['times_a_year'];
            $document['payment'] = $payment;
        }

        return $document;
    }

    /** @param array<mixed> $values */
    private static function of(array $values): self
    {
        /** @var array<string, mixed> $fields */
        $fields = self::filled($values);

        return new self($fields);
    }

    /**
     * @param array<mixed> $values
     *
     * @return array<mixed>
     */
    private static function filled(array $values): array
    {
        $filled = [];

        foreach ($values as $name => $value) {
            $value = match (true) {
                \is_array($value) => self::filled($value),
                $value instanceof Mask => $value,
                \is_scalar($value) => str_replace("\r\n", "\n", (string) $value),
                default => '',
            };

            if ($value !== [] && (!\is_string($value) || trim($value) !== '')) {
                $filled[$name] = $value;
            }
        }

        // In one order, so that what is the same can be compared with ===.
        ksort($filled);

        return \is_int(array_key_first($filled)) ? array_values($filled) : $filled;
    }
}
