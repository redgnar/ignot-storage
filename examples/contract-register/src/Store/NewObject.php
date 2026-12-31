<?php

declare(strict_types=1);

namespace ContractRegister\Store;

final readonly class NewObject
{
    /** @param array<string, mixed> $content */
    public function __construct(
        public ObjectType $type,
        public ObjectId $id,
        public array $content,
    ) {}

    /** The same object with nothing at these places of its content. */
    public function without(string ...$pointers): self
    {
        $content = $this->content;

        foreach ($pointers as $pointer) {
            $content = self::cleared($content, explode('/', ltrim($pointer, '/')));
        }

        return new self($this->type, $this->id, $content);
    }

    /**
     * @template K of array-key
     *
     * @param array<K, mixed> $content
     * @param list<string> $path
     *
     * @return array<K, mixed>
     */
    private static function cleared(array $content, array $path): array
    {
        foreach ($content as $name => $value) {
            if ((string) $name === ($path[0] ?? null)) {
                $content[$name] = \is_array($value) && \count($path) > 1 ? self::cleared($value, \array_slice($path, 1)) : null;
            }
        }

        return $content;
    }
}
