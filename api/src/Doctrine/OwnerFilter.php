<?php

namespace App\Doctrine;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query\Filter\SQLFilter;

/**
 * Cloisonnement central (défense en profondeur) : pendant une requête HTTP authentifiée, toute lecture Doctrine d'une
 * table qui a un propriétaire (owner_id) est automatiquement limitée aux lignes du compte connecté. Même une requête
 * oubliée dans un dépôt ne peut donc pas renvoyer les données d'un autre compte. Activé par OwnerFilterSubscriber ;
 * jamais en ligne de commande (rappels, administration).
 */
final class OwnerFilter extends SQLFilter
{
    public const NAME = 'owner';

    public function addFilterConstraint(ClassMetadata $targetEntity, string $targetTableAlias): string
    {
        if (!$targetEntity->hasAssociation('owner') || !$this->hasParameter('owner')) {
            return '';
        }
        $hex = trim($this->getParameter('owner'), "'");
        if (!preg_match('/^[0-9a-f]{32}$/', $hex)) {
            return '1 = 0'; // paramètre inattendu : on ne renvoie rien plutôt que trop
        }

        // Littéral hexadécimal (BINARY(16) en MySQL / MariaDB). SQLite (tests) range la même valeur en texte : on convertit.
        $value = $this->getConnection()->getDatabasePlatform() instanceof SQLitePlatform ? "CAST(X'$hex' AS TEXT)" : "X'$hex'";

        return sprintf('%s.owner_id = %s', $targetTableAlias, $value);
    }
}
