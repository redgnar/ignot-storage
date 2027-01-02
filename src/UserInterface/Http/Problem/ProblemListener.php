<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Problem;

use App\Application\Access\Exception\AccessRefusal;
use App\Application\Access\Exception\AccessTokenRefused;
use App\Application\Access\Exception\ChangesNotReadable;
use App\Application\Access\Exception\ProfileNotFound;
use App\Application\Access\Exception\TokenForOneFile;
use App\Application\Access\Exception\TypeNotReadable;
use App\Application\Access\Issuer\Exception\IssuerNotFound;
use App\Application\Files\Exception\FileNotFound;
use App\Application\Migrations\Exception\MigrationNotFound;
use App\Application\Objects\Exception\ChangeNotReached;
use App\Application\Objects\Exception\DeletionNotKnown;
use App\Application\Objects\Exception\DeletionTooLarge;
use App\Application\Objects\Exception\ObjectNotFound;
use App\Application\Objects\Exception\ObjectReferenced;
use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\Exception\ReadInterrupted;
use App\Application\Objects\Exception\RestoringRefused;
use App\Application\Objects\Exception\RestoringTooLarge;
use App\Application\Objects\Exception\RevisionNotFound;
use App\Application\Objects\Exception\RevisionNotRestorable;
use App\Application\Objects\Exception\TypeChangedMeanwhile;
use App\Application\Objects\Exception\TypeNotAudited;
use App\Application\Objects\Exception\TypeNotErasable;
use App\Application\Objects\Exception\TypeNotVersioned;
use App\Application\Objects\Exception\ValueTaken;
use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Objects\Exception\WritesRefused;
use App\Application\Objects\FieldReferrers;
use App\Application\Objects\QueryFinding;
use App\Application\Objects\UniqueCheck;
use App\Application\Objects\WriteFinding;
use App\Application\Types\Exception\DefinitionLockTaken;
use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\Exception\ValuesShared;
use App\Domain\Access\Exception\AccessTokenRequestNotValid;
use App\Domain\Access\Exception\ProfileNotValid;
use App\Domain\Access\Issuer\Exception\IssuerNotValid;
use App\Domain\Files\Exception\FileIdTaken;
use App\Domain\Files\Exception\FileIsRemoved;
use App\Domain\Files\Exception\FileNotAccepted;
use App\Domain\Files\Exception\FileTooLarge;
use App\Domain\Migrations\Exception\MigrationAlreadySwitched;
use App\Domain\Migrations\Exception\MigrationNotValid;
use App\Domain\Objects\Exception\ObjectIsDeleted;
use App\Domain\Objects\Exception\ObjectNotValid;
use App\Domain\Objects\Exception\RevisionWithoutContent;
use App\Domain\Objects\Exception\UnexpectedRevision;
use App\Domain\Objects\Exception\WritesNotValid;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Exception\DefinitionNotValid;
use App\Domain\Types\Exception\TypeAlreadyDefined;
use App\Domain\Types\Exception\TypeIsMigrating;
use App\Domain\Types\Exception\TypeNeedsMigration;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Serializer\Exception\ExtraAttributesException;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/** The only place where an exception is given an HTTP status. */
final readonly class ProblemListener
{
    public function __construct(private LoggerInterface $refusals) {}

    /** Before the framework logs the exception: a refusal is not an error of the service. */
    #[AsEventListener(priority: 16)]
    public function refusal(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();
        $response = match (true) {
            $exception instanceof DefinitionNotValid, $exception instanceof ObjectNotValid, $exception instanceof ProfileNotValid, $exception instanceof AccessTokenRequestNotValid, $exception instanceof IssuerNotValid, $exception instanceof MigrationNotValid, $exception instanceof WritesNotValid => self::bodyNotValid($exception)->toResponse(),
            $exception instanceof AccessTokenRefused => new Problem(Response::HTTP_UNAUTHORIZED, $exception->getMessage())->toResponse(['WWW-Authenticate' => 'Bearer']),
            $exception instanceof TokenForOneFile, $exception instanceof TypeNotReadable, $exception instanceof ChangesNotReadable => new Problem(Response::HTTP_FORBIDDEN, $exception->getMessage())->toResponse(),
            $exception instanceof RevisionNotRestorable, $exception instanceof TypeNeedsMigration => new Problem(Response::HTTP_CONFLICT, $exception->getMessage(), self::errors($exception->findings))->toResponse(),
            $exception instanceof RestoringRefused => self::restoringRefused($exception)->toResponse(),
            $exception instanceof WritesRefused => self::writesRefused($exception)->toResponse(),
            $exception instanceof ObjectReferenced => self::referenced($exception)->toResponse(),
            $exception instanceof ValueTaken => self::taken($exception)->toResponse(),
            $exception instanceof ValuesShared => self::shared($exception)->toResponse(),
            $exception instanceof QueryNotValid => self::queryNotValid($exception)->toResponse(),
            $exception instanceof RequestNotValid => new Problem(Response::HTTP_BAD_REQUEST, $exception->getMessage(), $exception->errors)->toResponse(),
            $exception instanceof FileTooLarge => new Problem(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, $exception->getMessage())->toResponse(),
            $exception instanceof FileNotAccepted => new Problem(Response::HTTP_UNPROCESSABLE_ENTITY, 'The file is not accepted.', [['part' => 'file', 'code' => $exception->finding, 'message' => $exception->getMessage()]])->toResponse(),
            $exception instanceof FileIdTaken, $exception instanceof DeletionNotKnown, $exception instanceof RestoringTooLarge, $exception instanceof TypeIsMigrating, $exception instanceof MigrationAlreadySwitched, $exception instanceof TypeAlreadyDefined, $exception instanceof ChangeNotReached, $exception instanceof TypeNotAudited, $exception instanceof TypeNotVersioned, $exception instanceof TypeNotErasable, $exception instanceof DeletionTooLarge, $exception instanceof RevisionWithoutContent => new Problem(Response::HTTP_CONFLICT, $exception->getMessage())->toResponse(),
            $exception instanceof FileNotFound, $exception instanceof IssuerNotFound, $exception instanceof MigrationNotFound, $exception instanceof ProfileNotFound, $exception instanceof TypeNotFound, $exception instanceof ObjectNotFound, $exception instanceof RevisionNotFound => new Problem(Response::HTTP_NOT_FOUND, $exception->getMessage())->toResponse(),
            $exception instanceof ObjectIsDeleted, $exception instanceof FileIsRemoved => new Problem(Response::HTTP_GONE, $exception->getMessage())->toResponse(),
            $exception instanceof UnexpectedRevision => new Problem(Response::HTTP_PRECONDITION_FAILED, $exception->getMessage())->toResponse(),
            $exception instanceof DefinitionLockTaken, $exception instanceof WriteInterrupted, $exception instanceof TypeChangedMeanwhile => new Problem(Response::HTTP_SERVICE_UNAVAILABLE, $exception->getMessage())->toResponse(['Retry-After' => '5']),
            $exception instanceof ReadInterrupted => new Problem(Response::HTTP_SERVICE_UNAVAILABLE, $exception->getMessage())->toResponse(),
            $exception instanceof ExtraAttributesException => self::unknownParameters($exception)->toResponse(),
            $exception instanceof HttpExceptionInterface && $exception->getStatusCode() < 500 => self::http($exception)->toResponse($exception->getHeaders()),
            default => null,
        };

        if ($response !== null) {
            $event->setResponse($response);
        }

        if ($exception instanceof AccessRefusal && $response !== null) {
            $this->log($response->getStatusCode(), $exception);
        }
    }

    /** After the framework logged the exception, which is the only place that says what went wrong. */
    #[AsEventListener(priority: -64)]
    public function failure(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();
        [$status, $headers] = $exception instanceof HttpExceptionInterface
            ? [$exception->getStatusCode(), $exception->getHeaders()]
            : [Response::HTTP_INTERNAL_SERVER_ERROR, []];
        $event->setResponse(new Problem($status, 'The service failed to answer.')->toResponse($headers));
    }

    /** One line for each refused request, however many there are: to limit them is up to the proxy in front. */
    private function log(int $status, AccessRefusal $refusal): void
    {
        try {
            $issuer = $refusal instanceof AccessTokenRefused ? $refusal->issuer : null;
            $about = ['status' => $status, 'reason' => $refusal->reason->value, 'profile' => $refusal->profile->value ?? 'not known'];
            $issuer === null
                ? $this->refusals->info('Access refused with {status}: {reason}. Profile: {profile}.', $about)
                : $this->refusals->info('Access refused with {status}: {reason}. Profile: {profile}. Issuer: {issuer}.', $about + ['issuer' => $issuer->value]);
        } catch (\Throwable) {
            // The answer matters more than the line.
        }
    }

    private static function bodyNotValid(DefinitionNotValid|ObjectNotValid|ProfileNotValid|AccessTokenRequestNotValid|IssuerNotValid|MigrationNotValid|WritesNotValid $exception): Problem
    {
        $errors = self::errors($exception->findings);
        $malformed = ($errors[0]['code'] ?? null) === 'source.malformed_json';

        return new Problem($malformed ? Response::HTTP_BAD_REQUEST : Response::HTTP_UNPROCESSABLE_ENTITY, $exception->getMessage(), $errors);
    }

    /** @return list<array{pointer: string, code: string, message: string}> */
    private static function errors(ErrorReport $findings): array
    {
        return array_map(
            static fn(MappingError $finding): array => ['pointer' => $finding->pointer->toString(), 'code' => $finding->code, 'message' => $finding->message],
            $findings->errors,
        );
    }

    private static function referenced(ObjectReferenced $exception): Problem
    {
        return new Problem(Response::HTTP_CONFLICT, $exception->getMessage(), array_map(
            static fn(FieldReferrers $one): array => self::pointing($one) + ['code' => 'object.referenced', 'message' => $one->message()],
            iterator_to_array($exception->referrers, false),
        ));
    }

    private static function restoringRefused(RestoringRefused $exception): Problem
    {
        $errors = [];

        foreach ($exception->findings as $one) {
            $errors[] = ['type' => $one->key->type->value, 'id' => $one->key->id->value, 'pointer' => $one->error->pointer->toString()]
                + ($one->holder === null ? [] : ['ids' => [$one->holder->value]])
                + ['code' => $one->error->code, 'message' => $one->error->message];
        }

        return new Problem(Response::HTTP_CONFLICT, $exception->getMessage(), $errors);
    }

    private static function writesRefused(WritesRefused $exception): Problem
    {
        return new Problem($exception->isOfTheStore() ? Response::HTTP_CONFLICT : Response::HTTP_UNPROCESSABLE_ENTITY, $exception->getMessage(), array_map(
            static fn(WriteFinding $one): array => ['pointer' => $one->at->toString()] + ($one->referrers === null ? [] : self::pointing($one->referrers)) + ($one->holder === null ? [] : ['ids' => [$one->holder->value]]) + ['code' => $one->code, 'message' => $one->message],
            iterator_to_array($exception->findings, false),
        ));
    }

    /** @return array{type: string, field: string, ids: list<string>} */
    private static function pointing(FieldReferrers $referrers): array
    {
        return [
            'type' => $referrers->field->type->definition->name->value,
            'field' => $referrers->field->field->path(),
            'ids' => array_map(static fn(ObjectId $id): string => $id->value, iterator_to_array($referrers->ids, false)),
        ];
    }

    private static function taken(ValueTaken $exception): Problem
    {
        $errors = [];

        foreach ($exception->values as $value) {
            $finding = $value->finding();
            $errors[] = ['pointer' => $finding->pointer->toString(), 'ids' => [$value->holder->value], 'code' => $finding->code, 'message' => $finding->message];
        }

        return new Problem(Response::HTTP_CONFLICT, $exception->getMessage(), $errors);
    }

    private static function shared(ValuesShared $exception): Problem
    {
        $errors = [];

        foreach ($exception->values as $value) {
            $errors[] = [
                'pointer' => '/unique/' . $value->rule,
                'ids' => array_map(static fn(ObjectId $id): string => $id->value, iterator_to_array($value->named, false)),
                'code' => 'definition.values_shared',
                'message' => \sprintf('%d objects have the same %s.', $value->objects, UniqueCheck::named($value->fields)),
            ];
        }

        return new Problem(Response::HTTP_CONFLICT, $exception->getMessage(), $errors);
    }

    private static function queryNotValid(QueryNotValid $exception): Problem
    {
        return new Problem(Response::HTTP_BAD_REQUEST, $exception->getMessage(), array_map(
            static fn(QueryFinding $finding): array => ['parameter' => $finding->parameter, 'code' => $finding->code, 'message' => $finding->message],
            $exception->findings,
        ));
    }

    private static function unknownParameters(ExtraAttributesException $exception): Problem
    {
        return new Problem(Response::HTTP_BAD_REQUEST, 'The query is not valid.', array_map(
            static fn(string $name): array => ['parameter' => $name, 'code' => 'query.unknown_parameter', 'message' => 'There is no such parameter.'],
            $exception->getExtraAttributes(),
        ));
    }

    private static function http(HttpExceptionInterface $exception): Problem
    {
        $refusal = $exception->getPrevious();

        if (!$refusal instanceof ValidationFailedException) {
            return new Problem($exception->getStatusCode(), $exception->getMessage());
        }

        $errors = [];

        foreach ($refusal->getViolations() as $violation) {
            $errors[] = ['parameter' => $violation->getPropertyPath(), 'code' => 'query.not_valid', 'message' => (string) $violation->getMessage()];
        }

        return new Problem($exception->getStatusCode(), 'The query is not valid.', $errors);
    }
}
