<?php

declare(strict_types=1);

namespace App\Domain\Migrations\Document;

use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\Document\RepeatedKeys;
use App\Domain\Migrations\CastStep;
use App\Domain\Migrations\Exception\MigrationNotValid;
use App\Domain\Migrations\MigrationRequest;
use App\Domain\Migrations\MoveStep;
use App\Domain\Migrations\RemoveStep;
use App\Domain\Migrations\RenameStep;
use App\Domain\Migrations\SetStep;
use App\Domain\Migrations\Steps;
use App\Domain\Types\Exception\DefinitionNotValid;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeDefinitionParser;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;
use Ingot\Error\MappingFailed;
use Ingot\JsonPointer;
use Ingot\MapperBuilder;
use Ingot\Source;
use Ingot\TreeMapper;

/** Reads a migration, whose definition is judged as one that is sent alone, each finding at its own pointer. */
final readonly class MigrationDocuments
{
    public const int MAX_BYTES = 1024 * 1024;

    private TreeMapper $mapper;

    public function __construct(private TypeDefinitionParser $definitions)
    {
        $this->mapper = MapperBuilder::create()->withSchemaResolver(AccessDocuments::schemaOf(...))->build();
    }

    /** @throws MigrationNotValid */
    public function parse(string $json): MigrationRequest
    {
        $findings = RepeatedKeys::check($json);
        $sent = json_decode($json);

        if (!$findings->isEmpty()) {
            throw new MigrationNotValid($findings);
        }

        $definition = null;

        if ($sent instanceof \stdClass && property_exists($sent, 'definition')) {
            try {
                $definition = $this->definition($sent->definition);
            } catch (DefinitionNotValid $refusal) {
                $findings = self::within('definition', $refusal->findings);
            }

            unset($sent->definition);
        } elseif ($sent instanceof \stdClass) {
            $findings = ErrorReport::of(new MappingError(self::at('definition'), 'schema.required', 'A migration has the new definition of the type.'));
        }

        try {
            $document = $this->mapper->map(StepsDocument::class, $sent instanceof \stdClass ? Source::array($sent) : Source::json($json));
        } catch (MappingFailed $refusal) {
            throw new MigrationNotValid($findings->merge($refusal->report()));
        }

        $findings = $findings->merge(self::check($document));

        return $findings->isEmpty() && $definition !== null
            ? new MigrationRequest($definition, new Steps(...array_merge(...array_map(static fn(StepDocument $one): array => $one->steps(), $document->steps))), $document->dryRun)
            : throw new MigrationNotValid($findings);
    }

    /** The document parse() makes the same request of, except that it is no dry run. */
    public function write(MigrationRequest $request): string
    {
        $steps = [];

        foreach ($request->steps as $step) {
            $steps[] = match (true) {
                $step instanceof RenameStep => ['rename' => ['from' => $step->from->value, 'to' => $step->to->value]],
                $step instanceof MoveStep => ['move' => ['from' => $step->from->value, 'to' => $step->to->value]],
                $step instanceof SetStep => ['set' => ['field' => $step->field->value, 'value' => $step->value->value]],
                $step instanceof CastStep => ['cast' => ['field' => $step->field->value, 'on_error' => $step->onError->value]],
                $step instanceof RemoveStep => ['remove' => ['field' => $step->field->value]],
                default => throw new \LogicException(\sprintf('No document for "%s".', $step::class)),
            };
        }

        return \sprintf('{"definition":%s,"steps":%s}', $this->definitions->write($request->definition), json_encode($steps, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE));
    }

    public static function within(string $member, ErrorReport $findings): ErrorReport
    {
        return ErrorReport::of(...array_map(static fn(MappingError $one): MappingError => new MappingError(self::at($member)->join($one->pointer), $one->code, $one->message, $one->input), $findings->errors));
    }

    /** @throws DefinitionNotValid */
    private function definition(mixed $sent): TypeDefinition
    {
        try {
            return $this->definitions->parse(json_encode($sent, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION));
        } catch (\JsonException) {
            throw new DefinitionNotValid(ErrorReport::of(new MappingError(JsonPointer::root(), 'definition.number_too_large', 'A number in it is too large to be kept.')));
        }
    }

    private static function check(StepsDocument $document): ErrorReport
    {
        $findings = [];

        foreach ($document->steps as $index => $step) {
            if (\count($step->steps()) !== 1) {
                $findings[] = new MappingError(self::at('steps')->append($index), 'migration.not_one_step', 'A step is an object with one member: "rename", "move", "set", "cast" or "remove".');
            }
        }

        return ErrorReport::of(...$findings);
    }

    private static function at(string $member): JsonPointer
    {
        return JsonPointer::root()->append($member);
    }
}
