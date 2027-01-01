<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Migrations\Port\DefinitionSwitch;
use App\Domain\Types\TypeNames;
use Doctrine\DBAL\Connection;

final readonly class DbalDefinitionSwitch implements DefinitionSwitch
{
    /** @param int $seconds how long it goes on asking for a lock */
    public function __construct(private Connection $connection, private int $seconds = 10) {}

    public function run(callable $work): void
    {
        new ShortWaits($this->connection, $this->seconds)->transaction($work(...));
    }

    public function close(TypeNames $types): void
    {
        $gate = new TypeGate($this->connection);

        foreach ($types as $type) {
            $gate->close($type);
        }
    }
}
