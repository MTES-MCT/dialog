<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\MetabaseMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add measures data (types, max speeds, vehicles) to analytics_regulation_order_record';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            'ALTER TABLE analytics_regulation_order_record
                ADD COLUMN IF NOT EXISTS measure_types TEXT,
                ADD COLUMN IF NOT EXISTS max_speeds TEXT,
                ADD COLUMN IF NOT EXISTS all_vehicles BOOLEAN,
                ADD COLUMN IF NOT EXISTS restricted_types TEXT,
                ADD COLUMN IF NOT EXISTS exempted_types TEXT,
                ADD COLUMN IF NOT EXISTS heavyweight_max_weights TEXT;',
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql(
            'ALTER TABLE analytics_regulation_order_record
                DROP COLUMN IF EXISTS measure_types,
                DROP COLUMN IF EXISTS max_speeds,
                DROP COLUMN IF EXISTS all_vehicles,
                DROP COLUMN IF EXISTS restricted_types,
                DROP COLUMN IF EXISTS exempted_types,
                DROP COLUMN IF EXISTS heavyweight_max_weights;',
        );
    }
}
