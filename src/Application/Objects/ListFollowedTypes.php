<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Access\Exception\AccessTokenRefused;
use App\Application\Access\Exception\TokenForOneFile;
use App\Application\Access\Reader;
use App\Application\Access\VisibleTypes;
use App\Application\Objects\Port\ChangeReader;
use App\Application\Objects\Port\StoreMarks;
use App\Application\PageSize;
use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\Port\TypeCatalogue;
use App\Application\Types\SearchWords;
use App\Domain\Types\TypeName;

/** Every type whose changes somebody can read, and how far each is. */
final readonly class ListFollowedTypes
{
    public function __construct(private VisibleTypes $types, private TypeCatalogue $catalogue, private StoreMarks $marks, private ChangeReader $changes) {}

    /**
     * @throws TypeNotFound
     * @throws TokenForOneFile
     * @throws AccessTokenRefused
     */
    public function __invoke(Reader $reader, PageSize $size, ?TypeName $cursor): FollowedTypes
    {
        $mark = $this->marks->current();
        $followed = [];
        $last = null;

        do {
            $named = $this->catalogue->search(SearchWords::in(''), $size, $cursor, $reader->types());

            foreach ($named->first($size) as $summary) {
                $cursor = $summary->name;
                $type = $this->types->followed($reader, $cursor)?->type;

                if ($type === null) {
                    continue;
                }

                // No page says that a type was left out.
                if (\count($followed) === $size->value) {
                    return new FollowedTypes($last, ...$followed);
                }

                $last = $cursor;
                $newest = $this->changes->newest($type);
                $followed[] = new FollowedType($cursor, $newest === null ? null : new ChangePosition($mark, $type->version->major, $newest));
            }
        } while (\count($named) > $size->value);

        return new FollowedTypes(null, ...$followed);
    }
}
