<?php

declare(strict_types=1);

namespace App\Application\Metrics;

use App\Domain\Types\TypeName;

/** What is known so far about the request that is answered now. */
final class RequestMeasures
{
    private int $began = 0;

    /** @var array<string, true> by the names of types that are there */
    private array $seen = [];

    private bool $isRefused = false;

    private int $queries = 0;

    private int $inDatabase = 0;

    private int $atLocks = 0;

    private ?int $objects = null;

    private ?MeasuredList $list = null;

    private int $writes = 0;

    private int $repeats = 0;

    private int $abandoned = 0;

    public function begin(): void
    {
        $this->forget();
        $this->began = hrtime(true);
    }

    public function forget(): void
    {
        $this->seen = [];
        $this->isRefused = false;
        $this->objects = null;
        $this->list = null;
        $this->began = $this->queries = $this->inDatabase = $this->atLocks = $this->writes = $this->repeats = $this->abandoned = 0;
    }

    /** Only the name of a type that is there can become a label. */
    public function sees(TypeName $type): void
    {
        $this->seen[$type->value] = true;
    }

    /** Whoever asked is not told about the type, so it is not counted for it. */
    public function refuse(): void
    {
        $this->isRefused = true;
    }

    /** @param int $nanoseconds until the database had answered */
    public function query(int $nanoseconds, bool $asksForLock): void
    {
        ++$this->queries;
        $this->inDatabase += $nanoseconds;
        $this->atLocks += $asksForLock ? $nanoseconds : 0;
    }

    /** @param int $nanoseconds spent on the rows of a query that was counted already */
    public function fetch(int $nanoseconds): void
    {
        $this->inDatabase += $nanoseconds;
    }

    public function list(MeasuredList $list): void
    {
        $this->list = $list;
    }

    public function objects(int $count): void
    {
        $this->objects = ($this->objects ?? 0) + $count;
    }

    /** What an attempt wrote is gone when it is run again or refused. */
    public function forgetObjects(): void
    {
        $this->objects = null;
    }

    /** @param int $repeats how many times more than once it was run */
    public function write(int $repeats, bool $isAbandoned): void
    {
        ++$this->writes;
        $this->repeats += $repeats;
        $this->abandoned += $isAbandoned ? 1 : 0;
    }

    /** @param TypeName|null $named the type the address names, whether it is there or not */
    public function finish(RouteName $route, ?TypeName $named, int $status): MeasuredRequest
    {
        return new MeasuredRequest(
            $route,
            $named !== null && !$this->isRefused && isset($this->seen[$named->value]) ? $named : null,
            $status,
            self::seconds(hrtime(true) - $this->began),
            $this->queries,
            self::seconds($this->inDatabase),
            $this->objects,
            $this->writes === 0 ? null : new MeasuredWrite(self::seconds($this->atLocks), $this->repeats, $this->abandoned),
            $this->list,
        );
    }

    private static function seconds(int $nanoseconds): float
    {
        return $nanoseconds / 1_000_000_000;
    }
}
