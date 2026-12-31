<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Access\VisibleType;
use App\Application\Objects\Exception\TypeChangedMeanwhile;
use App\Domain\Objects\ChangeNumber;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\TypeHistory;
use App\Domain\Types\TypeRepository;
use App\Domain\Types\TypeVersion;

/** What somebody sees of what each version of a type wrote. To be asked only after what was written has been read. */
final class SeenVersions
{
    private ?TypeHistory $history = null;

    /** @var array<string, Fields|null> by the versions */
    private array $fields = [];

    public function __construct(private readonly TypeRepository $types, private readonly VisibleType $type) {}

    /**
     * @return Fields|null null when nothing is seen
     *
     * @throws TypeChangedMeanwhile
     */
    public function of(TypeVersion $version): ?Fields
    {
        $key = $version->toString();

        if (!\array_key_exists($key, $this->fields)) {
            $this->fields[$key] = $version->equals($this->type->type->version) ? $this->type->type->definition->fields : $this->former($version);
        }

        return $this->fields[$key];
    }

    /** @throws TypeChangedMeanwhile */
    private function former(TypeVersion $version): ?Fields
    {
        $history = $this->history();
        $then = $this->types->definitionIn($this->type->type, $version)->fields;

        return $version->major->value === $this->type->type->version->major->value
            ? $this->type->since($then)
            : $this->type->before($then, $history->successionFrom($version->major));
    }

    /** @throws TypeChangedMeanwhile */
    public function at(ChangeNumber $change): TypeVersion
    {
        return $this->history()->at($change);
    }

    /** @throws TypeChangedMeanwhile when the type is not any more what somebody was judged by */
    private function history(): TypeHistory
    {
        if ($this->history === null) {
            $history = $this->types->history($this->type->type);
            $this->history = $history->newest()->equals($this->type->type->version) ? $history : throw new TypeChangedMeanwhile();
        }

        return $this->history;
    }
}
