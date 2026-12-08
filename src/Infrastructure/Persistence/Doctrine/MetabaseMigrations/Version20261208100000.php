<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\MetabaseMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create analytics_measure table for measures extract (type, max speed, vehicles)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            'CREATE TABLE IF NOT EXISTS analytics_measure (
                id UUID NOT NULL,
                uploaded_at TIMESTAMP(0) NOT NULL,
                record_uuid UUID NOT NULL,
                measure_uuid UUID NOT NULL,
                type VARCHAR(17) NOT NULL,
                max_speed INTEGER,
                all_vehicles BOOLEAN NOT NULL,
                restricted_types TEXT,
                exempted_types TEXT,
                heavyweight_max_weight DOUBLE PRECISION,
                PRIMARY KEY(id)
            );',
        );

        $this->addSql(
            'CREATE INDEX IF NOT EXISTS idx_analytics_measure_uploaded_at
            ON analytics_measure (uploaded_at);',
        );

        $this->addSql(
            'CREATE INDEX IF NOT EXISTS idx_analytics_measure_record_uuid
            ON analytics_measure (record_uuid);',
        );

        $this->addSql(
            'CREATE INDEX IF NOT EXISTS idx_analytics_measure_type
            ON analytics_measure (type);',
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS analytics_measure');
    }
}
