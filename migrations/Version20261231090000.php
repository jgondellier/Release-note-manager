<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Regroupement par composant Jira : réglage du projet, conversion des composants (même table que les étiquettes)
 * et catégorie principale des sections. Les règles et projets existants gardent leur fonctionnement.
 */
final class Version20261231090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Regroupement des tickets par composant Jira';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\AbstractMySQLPlatform, 'Cette migration cible MySQL/MariaDB.');

        $this->addSql("ALTER TABLE project ADD component_grouping VARCHAR(20) DEFAULT 'none' NOT NULL");
        $this->addSql('ALTER TABLE release_section ADD group_title VARCHAR(255) DEFAULT NULL');
        $this->addSql("ALTER TABLE label_mapping ADD source VARCHAR(20) DEFAULT 'label' NOT NULL");
        $this->addSql('DROP INDEX uniq_label_mapping_project_label ON label_mapping');
        $this->addSql('CREATE UNIQUE INDEX uniq_label_mapping_project_source_label ON label_mapping (project_id, source, label)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\AbstractMySQLPlatform, 'Cette migration cible MySQL/MariaDB.');

        // Sans la colonne source, une règle de composant deviendrait une règle d'étiquette.
        $this->addSql("DELETE FROM label_mapping WHERE source = 'component'");
        $this->addSql('DROP INDEX uniq_label_mapping_project_source_label ON label_mapping');
        $this->addSql('CREATE UNIQUE INDEX uniq_label_mapping_project_label ON label_mapping (project_id, label)');
        $this->addSql('ALTER TABLE label_mapping DROP source');
        $this->addSql('ALTER TABLE release_section DROP group_title');
        $this->addSql('ALTER TABLE project DROP component_grouping');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
