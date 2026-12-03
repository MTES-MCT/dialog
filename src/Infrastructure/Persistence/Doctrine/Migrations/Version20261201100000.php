<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add regulation_order.website_url (link to the local authority website, ZFE regulations)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE regulation_order ADD website_url VARCHAR(255) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE regulation_order DROP website_url');
    }
}
