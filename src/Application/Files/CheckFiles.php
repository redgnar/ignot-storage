<?php

declare(strict_types=1);

namespace App\Application\Files;

use App\Application\Access\VisibleType;
use App\Application\Files\Port\FileReader;
use App\Application\Files\Port\FileStorage;
use App\Domain\Files\FileId;
use App\Domain\Files\StoredFile;
use App\Domain\Types\Type;
use App\Domain\Types\TypeName;
use Psr\Clock\ClockInterface;

final readonly class CheckFiles
{
    /** What is younger can be the work of somebody right now. */
    private const string GRACE = '1 day';

    private const int AT_ONCE = 1000;

    public function __construct(private TypesWithFiles $types, private FileReader $files, private FileStorage $storage, private ClockInterface $clock) {}

    /**
     * Changes nothing. It holds one line in memory for each file in the storage.
     *
     * @return \Generator<int, FileFinding>
     */
    public function __invoke(): \Generator
    {
        $overdue = $this->clock->now()->modify('-' . self::GRACE);
        $abandoned = $overdue->modify('-' . PurgeFiles::TIME_TO_NAME);
        $types = $bytes = [];

        foreach ($this->storage->places() as $place) {
            if ($place->type !== null && $place->id !== null) {
                $bytes[$place->type->value][$place->id->value] = $place->written < $overdue;
            } elseif ($place->written < $overdue) {
                yield FileFinding::unknown($place->path);
            }
        }

        foreach ($this->types as $type) {
            $name = $type->definition->name;
            $types[$name->value] = $type;

            foreach ($this->filesOf($type) as $file) {
                $problem = $this->problemOf($type, $file, isset($bytes[$name->value][$file->id->value]), $overdue, $abandoned);
                unset($bytes[$name->value][$file->id->value]);

                if ($problem !== null) {
                    yield FileFinding::about($problem, $name, $file);
                }
            }
        }

        foreach ($bytes as $name => $ids) {
            foreach (array_keys(array_filter($ids)) as $id) {
                if (!$this->isKnown($types[$name] ?? null, new FileId($id)) && $this->storage->has(new TypeName($name), new FileId($id))) {
                    yield FileFinding::unknown($name . '/' . $id);
                }
            }
        }
    }

    private function problemOf(Type $type, StoredFile $file, bool $hasBytes, \DateTimeImmutable $overdue, \DateTimeImmutable $abandoned): ?FileProblem
    {
        return match (true) {
            $file->removed !== null && $file->isRemoved() => $file->removed < $overdue ? FileProblem::RemovalOverdue : null,
            $file->object === null => $file->uploaded->at < $abandoned ? FileProblem::RemovalOverdue : FileProblem::Unclaimed,
            // What was uploaded or removed since the storage was listed is no loss.
            !$hasBytes && !$this->storage->has($type->definition->name, $file->id) && $this->files->find(VisibleType::everything($type), $file->id)?->isStored() === true => FileProblem::BytesMissing,
            default => null,
        };
    }

    /** @return \Generator<int, StoredFile> */
    private function filesOf(Type $type): \Generator
    {
        $after = null;

        do {
            $files = $this->files->page($type, $after, self::AT_ONCE);

            foreach ($files as $file) {
                $after = $file->id;

                yield $file;
            }
        } while (\count($files) === self::AT_ONCE);
    }

    private function isKnown(?Type $type, FileId $id): bool
    {
        return $type !== null && $this->files->find(VisibleType::everything($type), $id) !== null;
    }
}
