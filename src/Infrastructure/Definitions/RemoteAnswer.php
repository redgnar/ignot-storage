<?php

declare(strict_types=1);

namespace App\Infrastructure\Definitions;

use App\Application\Definitions\Exception\StoreRefused;

/** One object of an answer. Whatever is not as expected refuses the answer. */
final readonly class RemoteAnswer
{
    private function __construct(private int $status, private string $request, private \stdClass $members) {}

    public static function of(int $status, string $request, string $body): self
    {
        $members = json_decode($body);

        return $members instanceof \stdClass ? new self($status, $request, $members) : throw StoreRefused::another($status, $request);
    }

    /** What the problem says, when the answer is one. */
    public static function refusal(int $status, string $request, string $body): StoreRefused
    {
        $problem = json_decode($body);
        $detail = $problem instanceof \stdClass ? ($problem->detail ?? null) : null;
        $errors = $problem instanceof \stdClass && \is_array($problem->errors ?? null) ? $problem->errors : [];
        $said = [];

        foreach ($errors as $error) {
            if ($error instanceof \stdClass && \is_string($error->message ?? null)) {
                $said[] = trim((\is_string($error->pointer ?? null) ? $error->pointer : '') . ' ' . $error->message);
            }
        }

        return \is_string($detail)
            ? new StoreRefused($status, \sprintf('%s was refused with %d: %s', $request, $status, implode(' ', [$detail, ...$said])))
            : StoreRefused::another($status, $request);
    }

    public function text(string $name): string
    {
        return $this->textOrNull($name) ?? throw $this->another();
    }

    public function textOrNull(string $name): ?string
    {
        $value = property_exists($this->members, $name) ? $this->members->{$name} : throw $this->another();

        return \is_string($value) || $value === null ? $value : throw $this->another();
    }

    public function number(string $name): int
    {
        return $this->numberOrNull($name) ?? throw $this->another();
    }

    public function numberOrNull(string $name): ?int
    {
        $value = property_exists($this->members, $name) ? $this->members->{$name} : throw $this->another();

        return \is_int($value) || $value === null ? $value : throw $this->another();
    }

    public function is(string $name): bool
    {
        $value = $this->members->{$name} ?? null;

        return \is_bool($value) ? $value : throw $this->another();
    }

    public function has(string $name): bool
    {
        return property_exists($this->members, $name);
    }

    public function object(string $name): self
    {
        $value = $this->members->{$name} ?? null;

        return $value instanceof \stdClass ? new self($this->status, $this->request, $value) : throw $this->another();
    }

    /** @return list<string> */
    public function texts(string $name): array
    {
        $value = $this->members->{$name} ?? null;

        return \is_array($value)
            ? array_map(fn(mixed $one): string => \is_string($one) ? $one : throw $this->another(), array_values($value))
            : throw $this->another();
    }

    public function json(string $name): string
    {
        $value = $this->members->{$name} ?? null;

        return $value instanceof \stdClass ? json_encode($value, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) : throw $this->another();
    }

    /** @return list<self> */
    public function lists(string $name): array
    {
        $value = $this->members->{$name} ?? null;

        return array_map(
            fn(mixed $one): self => $one instanceof \stdClass ? new self($this->status, $this->request, $one) : throw $this->another(),
            \is_array($value) ? array_values($value) : throw $this->another(),
        );
    }

    public function another(): StoreRefused
    {
        return StoreRefused::another($this->status, $this->request);
    }
}
