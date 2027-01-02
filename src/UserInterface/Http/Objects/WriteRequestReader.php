<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use App\Application\Access\Reader;
use App\Application\Files\FileUpload;
use App\Application\Files\LocalFile;
use App\Domain\Files\FileId;
use App\Domain\Files\FileName;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\ExpectedRevision;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\ExpectedVersion;
use App\Domain\Types\Field\MediaType;
use App\UserInterface\Http\Door\DoorKeeper;
use App\UserInterface\Http\Problem\RequestNotValid;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;

/** Reads what a write has besides its document. What it cannot read it remembers, so that everything wrong is refused at once. */
final class WriteRequestReader
{
    public const string CALLER = 'Caller-Identity';

    public const string OF_THE_APPLICATION = 'With a key of its own, an application gives its name, or its name, a "/" and more.';

    public const string EXPECTED_REVISION = 'Expected-Revision';

    public const string EXPECTED_VERSION = 'Expected-Version';

    public const string FILE = 'file';

    /** @var list<array{parameter?: string, header?: string, part?: string, code: string, message: string}> */
    private array $errors = [];

    public function __construct(private readonly Request $request) {}

    public function id(): ?ObjectId
    {
        return $this->path('id', static fn(string $value): ObjectId => new ObjectId($value));
    }

    public function fileId(): ?FileId
    {
        return $this->path('id', static fn(string $value): FileId => new FileId($value));
    }

    /** The one part of the form that is read. */
    public function file(): ?FileUpload
    {
        $file = $this->request->files->all()[self::FILE] ?? null;

        try {
            if (!$file instanceof UploadedFile || $file->getError() === \UPLOAD_ERR_NO_FILE) {
                throw new ValueNotValid('The form has one file, in the part "file".');
            }

            if (!$file->isValid()) {
                throw new \RuntimeException('The upload was not received: ' . $file->getErrorMessage());
            }

            return new FileUpload(
                new FileName($file->getClientOriginalName()),
                new MediaType(strtolower(trim(explode(';', $file->getClientMimeType())[0]))),
                new LocalFile($file->getPathname()),
            );
        } catch (ValueNotValid $refusal) {
            $this->errors[] = ['part' => self::FILE, 'code' => 'part.not_valid', 'message' => $refusal->getMessage()];

            return null;
        }
    }

    public function revision(): ?RevisionNumber
    {
        // What is not a whole number becomes 0, which no revision has.
        return $this->path('revision', static fn(string $value): RevisionNumber => new RevisionNumber((int) filter_var($value, \FILTER_VALIDATE_INT)));
    }

    public function caller(): ?CallerIdentity
    {
        return $this->header(self::CALLER, function (?string $value): CallerIdentity {
            $identity = new CallerIdentity($value ?? '');
            DoorKeeper::callerOf($this->request)->check($identity);

            return $identity;
        });
    }

    /** @param Reader|null $reader null without a token */
    public function writer(?Reader $reader): CallerIdentity|Reader|null
    {
        if ($reader !== null && $this->request->headers->has(self::CALLER)) {
            $this->errors[] = ['header' => self::CALLER, 'code' => 'header.not_valid', 'message' => 'An access token says who writes. Leave the header out.'];

            return null;
        }

        return $reader ?? $this->caller();
    }

    /** @return ExpectedRevision|null null when there is none, and when it is not valid */
    public function expectedRevision(): ?ExpectedRevision
    {
        return $this->header(self::EXPECTED_REVISION, static function (?string $value): ?ExpectedRevision {
            $number = filter_var($value, \FILTER_VALIDATE_INT);

            return $value === null ? null : new ExpectedRevision(\is_int($number) ? $number : -1);
        });
    }

    /** @return ExpectedVersion|null null when there is none, and when it is not valid */
    public function expectedVersion(): ?ExpectedVersion
    {
        return $this->header(self::EXPECTED_VERSION, static fn(?string $value): ?ExpectedVersion => $value === null ? null : ExpectedVersion::parse($value));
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
