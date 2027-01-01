<?php

declare(strict_types=1);

namespace ContractRegister\Register;

use ContractRegister\Store\ShownType;

/** What a contract calls its fields: the changes in changes/ are made while people work. */
enum ContractShape
{
    case Former;
    case Present;

    private const array TIMES_A_YEAR = ['yearly' => 1, 'half_yearly' => 2, 'quarterly' => 4, 'monthly' => 12];

    public static function of(ShownType $contract): self
    {
        return $contract->has('runs_until') ? self::Present : self::Former;
    }

    /** @param string $former the name in types/ */
    public function field(string $former): string
    {
        return $this === self::Present && $former === 'ends_on' ? 'runs_until' : $former;
    }

    /**
     * @param array<string, mixed> $content of either shape
     *
     * @return array<string, mixed>
     */
    public function fit(array $content): array
    {
        if ($this === self::Former) {
            return $content;
        }

        if (isset($content['ends_on'])) {
            $content['runs_until'] = $content['ends_on'];
        }

        if (\is_array($content['payment'] ?? null) && \is_string($content['payment']['frequency'] ?? null)) {
            $frequency = $content['payment']['frequency'];
            $content['payment']['times_a_year'] = self::TIMES_A_YEAR[$frequency] ?? $frequency;
            unset($content['payment']['frequency']);
        }

        unset($content['ends_on']);

        return $content;
    }
}
