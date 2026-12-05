<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Fin de contrat des infirmières (05/12) : deux colonnes facultatives, aucune donnée existante modifiée. */
final class Version20261205000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Infirmière : date de fin de contrat et date du dernier rappel envoyé';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Migration prévue pour MySQL ou MariaDB.');
        $this->addSql('ALTER TABLE nurse ADD contract_end DATE DEFAULT NULL, ADD contract_reminded_for DATE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Migration prévue pour MySQL ou MariaDB.');
        $this->addSql('ALTER TABLE nurse DROP contract_end, DROP contract_reminded_for');
    }
}
