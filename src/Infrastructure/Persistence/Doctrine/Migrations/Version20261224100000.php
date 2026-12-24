<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add organization.perimeter_department_codes (departments making up the perimeter of a multi-department organization, e.g. a DIR)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE organization ADD perimeter_department_codes TEXT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE organization DROP perimeter_department_codes');
    }
}
