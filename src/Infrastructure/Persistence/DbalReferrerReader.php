<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Objects\FieldReferrers;
use App\Application\Objects\LocatedField;
use App\Application\Objects\ObjectReferrers;
use App\Application\Objects\Port\ReferrerReader;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Types\Type;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeRepository;
use Doctrine\DBAL\Connection;

final readonly class DbalReferrerReader implements ReferrerReader
{
    public function __construct(private Connection $connection, private TypeRepository $types) {}

    public function of(TypeName $type, ObjectId $id): ObjectReferrers
    {
        /** @var list<array{name: string, field: string}> $paths */
        $paths = $this->connection->fetchAllAssociative(
            'SELECT s.name, r.field FROM type_references r JOIN types s ON s.id = r.type_id JOIN types t ON t.id = r.target_id WHERE t.name = ? ORDER BY s.name, r.field',
            [$type->value],
        );
        $referrers = [];

        foreach ($paths as ['name' => $name, 'field' => $path]) {
            $source = $this->types->find(new TypeName($name));
            $field = $source === null ? null : LocatedField::find($source->definition->fields, $path);

            if ($source?->isActive() === true && $field instanceof LocatedField) {
                $ids = $this->pointing($source, $field, $id, $name === $type->value);
                array_push($referrers, ...\count($ids) === 0 ? [] : [new FieldReferrers($source->definition->name, $field, $ids)]);
            }
        }

        return new ObjectReferrers(...$referrers);
    }

    private function pointing(Type $type, LocatedField $field, ObjectId $id, bool $sameType): ObjectIds
    {
        $key = $field->part === null ? 'id' : 'parent_id';
        $select = $this->connection->createQueryBuilder()
            ->select('DISTINCT ' . $key)
            ->from($field->part === null
                ? TypeTableNames::data($type->definition->name, $type->version->major)
                : TypeTableNames::part($type->definition->name, $type->version->major, $field->part->name))
            ->where($this->connection->quoteSingleIdentifier($field->field->name->value) . ' = :id')
            ->setParameter('id', $id->value)
            ->orderBy($key)
            ->setMaxResults(ObjectReferrers::NAMED);

        // What an object says about itself goes with it.
        if ($sameType) {
            $select->andWhere($key . ' <> :id');
        }

        /** @var list<string> $ids */
        $ids = $select->fetchFirstColumn();

        return new ObjectIds(...array_map(static fn(string $id): ObjectId => new ObjectId($id), $ids));
    }
}
