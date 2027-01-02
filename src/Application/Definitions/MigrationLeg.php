<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Domain\Migrations\MigrationRequest;

/** A migration with the definition it starts from. */
final readonly class MigrationLeg
{
    /** @param SentMigration|null $start null when nothing has to be changed in place before, or that is done */
    private function __construct(public ?SentMigration $start, public SentMigration $migration, public MigrationRequest $request) {}

    /**
     * Of several definitions before a migration only the last one counts: a change in place touches no object.
     *
     * @param int|null $done the number of the last file that is done, null when none is
     *
     * @return list<self>
     */
    public static function after(SentMigrations $files, ?int $done): array
    {
        $legs = [];
        $start = null;

        foreach ($files as $file) {
            if ($done !== null && $file->number <= $done) {
                continue;
            }

            if ($file->request === null) {
                $start = $file;

                continue;
            }

            $legs[] = new self($start, $file, $file->request);
            $start = null;
        }

        return $legs;
    }
}
