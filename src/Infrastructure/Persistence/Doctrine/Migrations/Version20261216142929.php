<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261216142929 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add regulation_order.updatable in order to have updatable (or not) regulation inserted by API';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE regulation_order ADD updatable BOOLEAN DEFAULT true NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE regulation_order DROP updatable');
    }
}
