<?php

declare(strict_types=1);

namespace ContractRegister\Store;

/** Stands where the store has masked a value, so that it is taken for the value nowhere. */
final readonly class Mask implements \JsonSerializable, \Stringable
{
    /** @param string $part what is left of the value, if anything */
    public function __construct(private string $part) {}

    /**
     * @param array<mixed> $content
     * @param list<string> $pointers
     *
     * @return array<mixed>
     */
    public static function in(array $content, array $pointers): array
    {
        foreach ($pointers as $pointer) {
            $content = self::at(explode('/', substr($pointer, 1)), $content);
        }

        return $content;
    }

    public static function isIn(mixed $value): bool
    {
        return $value instanceof self || (\is_array($value) && array_any($value, self::isIn(...)));
    }

    /**
     * @param non-empty-list<string> $path
     *
     * @return array<mixed>
     */
    private static function at(array $path, mixed $content): array
    {
        $name = array_shift($path);

        if (!\is_array($content) || !\array_key_exists($name, $content)) {
            throw new \UnexpectedValueException('The store masked something that is not there.');
        }

        $value = $content[$name];
        $content[$name] = $path === [] ? new self(\is_string($value) ? $value : '') : self::at($path, $value);

        return $content;
    }

    public function __toString(): string
    {
        return ltrim($this->part . ' (masked)');
    }

    /** Whatever is sent to the store is encoded first. */
    public function jsonSerialize(): never
    {
        throw new \LogicException('A mask is not written back.');
    }
}
