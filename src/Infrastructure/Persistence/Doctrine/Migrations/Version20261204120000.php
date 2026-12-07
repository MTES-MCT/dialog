<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261204120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create table fr_collectivity (COG administrative boundaries used to filter regulations by collectivity)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE IF NOT EXISTS fr_collectivity (type VARCHAR(12) NOT NULL, code VARCHAR(9) NOT NULL, name VARCHAR(255) NOT NULL, geometry geometry(GEOMETRY, 4326) NOT NULL, PRIMARY KEY(type, code))');
        $this->addSql('CREATE INDEX IF NOT EXISTS idx_fr_collectivity_geometry ON fr_collectivity USING GIST (geometry)');
        $this->addSql('COMMENT ON COLUMN fr_collectivity.geometry IS \'(DC2Type:geojson_geometry)\'');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE fr_collectivity');
    }
}
