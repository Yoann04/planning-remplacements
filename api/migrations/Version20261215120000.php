<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Sécurité (15/12) : version des jetons, adresse vérifiée, adresse en attente, compte désactivé ; jetons de
 * renouvellement et jetons à usage unique (invitation, mot de passe oublié, vérification). Aucune donnée supprimée.
 * Les comptes existants sont considérés comme vérifiés (créés par l'administrateur, adresse connue).
 */
final class Version20261215120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Sécurité : jetons de renouvellement, jetons à usage unique, champs de compte';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Migration prévue pour MySQL ou MariaDB.');
        $this->addSql('CREATE TABLE account_token (id BINARY(16) NOT NULL, type VARCHAR(12) NOT NULL, token_hash VARCHAR(64) NOT NULL, email VARCHAR(180) DEFAULT NULL, expires_at DATETIME NOT NULL, used_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, user_id BINARY(16) DEFAULT NULL, UNIQUE INDEX uniq_account_token_hash (token_hash), INDEX IDX_69B8784AA76ED395 (user_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE refresh_token (id BINARY(16) NOT NULL, token_hash VARCHAR(64) NOT NULL, family BINARY(16) NOT NULL, remember TINYINT NOT NULL, expires_at DATETIME NOT NULL, used_at DATETIME DEFAULT NULL, replaced_by BINARY(16) DEFAULT NULL, revoked_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, user_id BINARY(16) NOT NULL, INDEX idx_refresh_family (family), UNIQUE INDEX uniq_refresh_hash (token_hash), INDEX IDX_C74F2195A76ED395 (user_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE account_token ADD CONSTRAINT FK_69B8784AA76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE refresh_token ADD CONSTRAINT FK_C74F2195A76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE app_user ADD token_version INT DEFAULT 0 NOT NULL, ADD email_verified_at DATETIME DEFAULT NULL, ADD pending_email VARCHAR(180) DEFAULT NULL, ADD disabled_at DATETIME DEFAULT NULL');
        $this->addSql('UPDATE app_user SET email_verified_at = created_at');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Migration prévue pour MySQL ou MariaDB.');
        $this->addSql('ALTER TABLE account_token DROP FOREIGN KEY FK_69B8784AA76ED395');
        $this->addSql('ALTER TABLE refresh_token DROP FOREIGN KEY FK_C74F2195A76ED395');
        $this->addSql('DROP TABLE account_token');
        $this->addSql('DROP TABLE refresh_token');
        $this->addSql('ALTER TABLE app_user DROP token_version, DROP email_verified_at, DROP pending_email, DROP disabled_at');
    }
}
