<?php

namespace App\Entity;

use App\Enum\VacationZone;
use App\Repository\UserRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Uid\Uuid;

/** Compte utilisateur. Pas d'inscription publique : les comptes sont créés en ligne de commande (app:user:create). */
#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: 'app_user')]
class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\Column(length: 180, unique: true)]
    private string $email;

    /** Mot de passe haché (jamais en clair). */
    #[ORM\Column]
    private string $password = '';

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $roles = [];

    #[ORM\Column(length: 4, enumType: VacationZone::class)]
    private VacationZone $vacationZone = VacationZone::A;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /**
     * Dernier numéro d'ordre de synchronisation attribué à ce compte (voir Synced). Incrémenté en SQL par SyncListener :
     * jamais écrit par l'ORM, pour qu'une modification du compte ne le remette pas à une ancienne valeur.
     */
    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0], insertable: false, updatable: false)]
    private int $syncRev = 0;

    /** Les suppressions plus anciennes que ce numéro ont été purgées : un appareil plus en retard recharge tout. */
    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    private int $syncFloor = 0;

    /** Numéro d'ordre et heure du dernier changement des réglages (zone de vacances). */
    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    private int $settingsRev = 0;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $settingsUpdatedAt = null;

    public function __construct(string $email)
    {
        $this->id = Uuid::v7();
        $this->email = mb_strtolower(trim($email));
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getUserIdentifier(): string
    {
        return $this->email;
    }

    public function getRoles(): array
    {
        return array_values(array_unique([...$this->roles, 'ROLE_USER']));
    }

    public function getPassword(): string
    {
        return $this->password;
    }

    public function setPassword(string $hashedPassword): void
    {
        $this->password = $hashedPassword;
    }

    public function getVacationZone(): VacationZone
    {
        return $this->vacationZone;
    }

    public function setVacationZone(VacationZone $zone): void
    {
        $this->vacationZone = $zone;
    }

    public function getSyncFloor(): int
    {
        return (int) $this->syncFloor;
    }

    public function setSyncFloor(int $rev): void
    {
        $this->syncFloor = max((int) $this->syncFloor, $rev);
    }

    public function getSettingsRev(): int
    {
        return (int) $this->settingsRev;
    }

    public function setSettingsRev(int $rev): void
    {
        $this->settingsRev = $rev;
    }

    public function getSettingsUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->settingsUpdatedAt;
    }

    public function setSettingsUpdatedAt(\DateTimeImmutable $at): void
    {
        $this->settingsUpdatedAt = $at->setTimezone(new \DateTimeZone('UTC'));
    }

    public function eraseCredentials(): void
    {
    }
}
