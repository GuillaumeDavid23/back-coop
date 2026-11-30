<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Mode test par site, réglé par un super administrateur : inscriptions marquées
 * « test » et numérotation des factures et avoirs de test à part (type de
 * séquence distinct, la colonne type étant une simple chaîne).
 */
final class Version20261130120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute site.test_mode et registration.test';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE site ADD test_mode TINYINT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE registration ADD test TINYINT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE registration DROP test');
        $this->addSql('ALTER TABLE site DROP test_mode');
    }
}
