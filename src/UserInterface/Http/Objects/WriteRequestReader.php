<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use App\Application\Objects\KeepRevision;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\ExpectedRevision;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\Exception\ValueNotValid;
use App\UserInterface\Http\Problem\RequestNotValid;
use Symfony\Component\HttpFoundation\Request;

/** Reads the path and the headers of a write. What it cannot read it remembers, so that everything wrong is refused at once. */
final class WriteRequestReader
{
    public const string CALLER = 'Caller-Identity';

    public const string KEEP_REVISION = 'Keep-Revision';

    public const string EXPECTED_REVISION = 'Expected-Revision';

    /** @var list<array{parameter?: string, header?: string, code: string, message: string}> */
    private array $errors = [];

    public function __construct(private readonly Request $request) {}

    public function id(): ?ObjectId
    {
        return $this->path('id', static fn(string $value): ObjectId => new ObjectId($value));
    }

    public function revision(): ?RevisionNumber
    {
        // What is not a whole number becomes 0, which no revision has.
        return $this->path('revision', static fn(string $value): RevisionNumber => new RevisionNumber((int) filter_var($value, \FILTER_VALIDATE_INT)));
    }

    public function caller(): ?CallerIdentity
    {
        return $this->header(self::CALLER, static fn(?string $value): CallerIdentity => new CallerIdentity($value ?? ''));
    }

    public function keepRevision(): ?KeepRevision
    {
        return $this->header(self::KEEP_REVISION, static fn(?string $value): KeepRevision => match ($value) {
            null => KeepRevision::ByDefault,
            'true' => KeepRevision::Yes,
            'false' => KeepRevision::No,
            default => throw new ValueNotValid('It is "true" or "false".'),
        });
    }

    /** @return ExpectedRevision|null null when there is none, and when it is not valid */
    public function expectedRevision(): ?ExpectedRevision
    {
        return $this->header(self::EXPECTED_REVISION, static function (?string $value): ?ExpectedRevision {
            $number = filter_var($value, \FILTER_VALIDATE_INT);

            return $value === null ? null : new ExpectedRevision(\is_int($number) ? $number : -1);
        });
    }

    public function isRefused(): bool
    {
        return $this->errors !== [];
    }

    public function refusal(): RequestNotValid
    {
        return new RequestNotValid($this->errors);
    }

    /**
     * @template T of object
     *
     * @param callable(string): T $read
     *
     * @return T|null
     */
    private function path(string $name, callable $read): ?object
    {
        try {
            return $read($this->request->attributes->getString($name));
        } catch (ValueNotValid $refusal) {
            $this->errors[] = ['parameter' => $name, 'code' => 'path.not_valid', 'message' => $refusal->getMessage()];

            return null;
        }
    }

    /**
     * @template T of object|null
     *
     * @param callable(string|null): T $read
     *
     * @return T|null
     */
    private function header(string $name, callable $read): ?object
    {
        try {
            return $read($this->request->headers->get($name));
        } catch (ValueNotValid $refusal) {
            $this->errors[] = ['header' => $name, 'code' => 'header.not_valid', 'message' => $refusal->getMessage()];

            return null;
        }
    }
}
