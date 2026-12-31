<?php

declare(strict_types=1);

namespace App\Application\Files;

use App\Application\Files\Port\FileStorage;
use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Objects\Port\WriteTransaction;
use App\Domain\Files\FileId;
use App\Domain\Files\FileRepository;
use App\Domain\Files\StoredFile;
use App\Domain\Types\Type;
use Psr\Clock\ClockInterface;

final readonly class PurgeFiles
{
    public const string TIME_TO_NAME = '24 hours';

    private const int AT_ONCE = 500;

    public function __construct(
        private TypesWithFiles $types,
        private WriteTransaction $transaction,
        private FileRepository $files,
        private FileStorage $storage,
        private ClockInterface $clock,
    ) {}

    /**
     * It can break off anywhere, and be run again or twice at once.
     *
     * @return \Generator<int, PurgedFile>
     */
    public function __invoke(): \Generator
    {
        $now = $this->clock->now();
        $before = $now->modify('-' . self::TIME_TO_NAME);

        foreach ($this->types as $type) {
            $after = null;

            do {
                $ids = $this->files->toRemove($type, $before, $after, self::AT_ONCE);

                foreach ($ids as $id) {
                    $after = $id;
                    $purged = $this->purge($type, $id, $before, $now);

                    if ($purged !== null) {
                        yield $purged;
                    }
                }
            } while (\count($ids) === self::AT_ONCE);
        }
    }

    private function purge(Type $type, FileId $id, \DateTimeImmutable $before, \DateTimeImmutable $now): ?PurgedFile
    {
        // Committed before the bytes go, so that an object that names it now is refused and does not lose it.
        try {
            $file = $this->transaction->run(function () use ($type, $id, $before, $now): ?StoredFile {
                $file = $this->files->find($type, $id);

                if ($file?->abandon($before, $now) === true) {
                    $this->files->save($type, $file);
                }

                return $file;
            });
        } catch (WriteInterrupted) {
            // Somebody is naming or uploading it right now. The next purge looks again.
            return null;
        }

        if ($file === null || !$file->isRemoved()) {
            return null;
        }

        try {
            return $this->transaction->run(fn(): bool => $this->remove($type, $id)) ? new PurgedFile($type->definition->name, $file, null) : null;
        } catch (\RuntimeException $failure) {
            return new PurgedFile($type->definition->name, $file, $failure);
        }
    }

    /**
     * While its row is locked, nobody can upload another file under the id.
     *
     * @return bool false when another purge was here first
     */
    private function remove(Type $type, FileId $id): bool
    {
        if ($this->files->find($type, $id)?->isRemoved() !== true) {
            return false;
        }

        $this->storage->remove($type->definition->name, $id);
        $this->files->delete($type, $id);

        return true;
    }
}
