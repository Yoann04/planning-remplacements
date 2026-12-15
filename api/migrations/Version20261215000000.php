<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Mode hors connexion (15/12) : numéro d'ordre et heure de modification sur les lignes synchronisées, traces de
 * suppression, opérations déjà traitées. Rien n'est supprimé ni modifié dans les données existantes ; leur heure de
 * modification est fixée à l'heure de la migration (UTC).
 */
final class Version20261215000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Hors connexion : rev / updated_at, traces de suppression (tombstone), opérations traitées (sync_op)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Migration prévue pour MySQL ou MariaDB.');
        $this->addSql('CREATE TABLE sync_op (id BINARY(16) NOT NULL, status VARCHAR(12) NOT NULL, created_at DATETIME NOT NULL, owner_id BINARY(16) NOT NULL, INDEX idx_sync_op_created (created_at), INDEX IDX_B6D0B7D97E3C61F9 (owner_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE tombstone (id INT AUTO_INCREMENT NOT NULL, type VARCHAR(16) NOT NULL, entity_id BINARY(16) NOT NULL, rev BIGINT DEFAULT 0 NOT NULL, deleted_at DATETIME NOT NULL, created_at DATETIME NOT NULL, owner_id BINARY(16) NOT NULL, INDEX idx_tombstone_owner_rev (owner_id, rev), UNIQUE INDEX uniq_tombstone_entity (entity_id), INDEX IDX_32D245237E3C61F9 (owner_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE sync_op ADD CONSTRAINT FK_B6D0B7D97E3C61F9 FOREIGN KEY (owner_id) REFERENCES app_user (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE tombstone ADD CONSTRAINT FK_32D245237E3C61F9 FOREIGN KEY (owner_id) REFERENCES app_user (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE app_user ADD sync_rev BIGINT DEFAULT 0 NOT NULL, ADD sync_floor BIGINT DEFAULT 0 NOT NULL, ADD settings_rev BIGINT DEFAULT 0 NOT NULL, ADD settings_updated_at DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE cabinet ADD rev BIGINT DEFAULT 0 NOT NULL, ADD updated_at DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE note ADD rev BIGINT DEFAULT 0 NOT NULL, ADD updated_at DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE nurse ADD rev BIGINT DEFAULT 0 NOT NULL, ADD updated_at DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE personal_event ADD rev BIGINT DEFAULT 0 NOT NULL, ADD updated_at DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE rest ADD rev BIGINT DEFAULT 0 NOT NULL, ADD updated_at DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE work_day ADD rev BIGINT DEFAULT 0 NOT NULL, ADD updated_at DATETIME DEFAULT NULL');
        foreach (['cabinet', 'note', 'nurse', 'personal_event', 'rest', 'work_day'] as $t) {
            $this->addSql("UPDATE $t SET updated_at = UTC_TIMESTAMP()");
        }
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Migration prévue pour MySQL ou MariaDB.');
        $this->addSql('ALTER TABLE sync_op DROP FOREIGN KEY FK_B6D0B7D97E3C61F9');
        $this->addSql('ALTER TABLE tombstone DROP FOREIGN KEY FK_32D245237E3C61F9');
        $this->addSql('DROP TABLE sync_op');
        $this->addSql('DROP TABLE tombstone');
        $this->addSql('ALTER TABLE app_user DROP sync_rev, DROP sync_floor, DROP settings_rev, DROP settings_updated_at');
        $this->addSql('ALTER TABLE cabinet DROP rev, DROP updated_at');
        $this->addSql('ALTER TABLE note DROP rev, DROP updated_at');
        $this->addSql('ALTER TABLE nurse DROP rev, DROP updated_at');
        $this->addSql('ALTER TABLE personal_event DROP rev, DROP updated_at');
        $this->addSql('ALTER TABLE rest DROP rev, DROP updated_at');
        $this->addSql('ALTER TABLE work_day DROP rev, DROP updated_at');
    }
}
