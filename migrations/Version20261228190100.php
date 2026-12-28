<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261228190100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The one row of the change counter';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('INSERT INTO change_counter (id, last_seq) VALUES (1, 0)');
    }
}
