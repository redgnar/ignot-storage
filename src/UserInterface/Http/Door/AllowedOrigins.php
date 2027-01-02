<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Door;

/** The origins whose pages may read at the public door. */
final readonly class AllowedOrigins
{
    /** As a browser writes one: in lowercase, without a path, and a port only when it is not the usual one. */
    private const string ORIGIN = '~^(?!http:.*:80$|https:.*:443$)https?://[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*(:[1-9]\d{0,4})?$~D';

    /** @param list<string> $origins */
    private function __construct(private array $origins) {}

    public static function fromSetting(string $origins): self
    {
        $allowed = $origins === '' ? [] : explode(',', $origins);

        foreach ($allowed as $index => $origin) {
            if (preg_match(self::ORIGIN, $origin) !== 1) {
                throw new \InvalidArgumentException(\sprintf('Entry %d of ALLOWED_ORIGINS is not the origin of a page as a browser writes it, such as https://register.example.org. Each one is written out, and "*" is none.', $index + 1));
            }
        }

        return new self($allowed);
    }

    public function areSome(): bool
    {
        return $this->origins !== [];
    }

    public function allow(string $origin): bool
    {
        return \in_array($origin, $this->origins, true);
    }
}
