<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Make numbered_road reference points optional (entire road)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE numbered_road ALTER from_point_number DROP NOT NULL');
        $this->addSql('ALTER TABLE numbered_road ALTER from_side DROP NOT NULL');
        $this->addSql('ALTER TABLE numbered_road ALTER to_point_number DROP NOT NULL');
        $this->addSql('ALTER TABLE numbered_road ALTER to_side DROP NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // Échoue volontairement s'il existe des routes entières (ni PR ni côté) : à traiter
        // à la main avant de revenir en arrière, plutôt que de supprimer des localisations.
        $this->addSql('ALTER TABLE numbered_road ALTER from_point_number SET NOT NULL');
        $this->addSql('ALTER TABLE numbered_road ALTER from_side SET NOT NULL');
        $this->addSql('ALTER TABLE numbered_road ALTER to_point_number SET NOT NULL');
        $this->addSql('ALTER TABLE numbered_road ALTER to_side SET NOT NULL');
    }
}
