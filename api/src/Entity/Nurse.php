<?php

namespace App\Entity;

use App\Repository\NurseRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Infirmière remplacée, rattachée à un cabinet : son nom (libre) et, si l'utilisatrice la renseigne,
 * la date de fin du contrat de remplacement (rappel 5 jours avant, dans l'application et par e-mail).
 */
#[ORM\Entity(repositoryClass: NurseRepository::class)]
class Nurse implements Synced
{
    use SyncFields;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $owner;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Cabinet $cabinet;

    #[ORM\Column(length: 80)]
    private string $name;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $contractEnd = null;

    /** Date de fin pour laquelle l'e-mail de rappel est déjà parti (un seul e-mail par date de fin). */
    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $contractRemindedFor = null;

    public function __construct(Cabinet $cabinet, string $name, ?Uuid $id = null)
    {
        $this->id = $id ?? Uuid::v7();
        $this->owner = $cabinet->getOwner();
        $this->cabinet = $cabinet;
        $this->rename($name);
    }

    public function rename(string $name): void
    {
        $this->name = trim($name);
    }

    public static function syncType(): string
    {
        return 'nurse';
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getCabinet(): Cabinet
    {
        return $this->cabinet;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getOwner(): User
    {
        return $this->owner;
    }

    public function getContractEnd(): ?\DateTimeImmutable
    {
        return $this->contractEnd;
    }

    public function setContractEnd(?\DateTimeImmutable $end): void
    {
        $this->contractEnd = $end;
    }

    /** L'e-mail de rappel est-il déjà parti pour la date de fin actuelle ? (Une nouvelle date redéclenche un rappel.) */
    public function isReminded(): bool
    {
        return null !== $this->contractEnd && $this->contractRemindedFor?->format('Y-m-d') === $this->contractEnd->format('Y-m-d');
    }

    public function markReminded(): void
    {
        $this->contractRemindedFor = $this->contractEnd;
    }

    /** @return array{id: string, cabinetId: string, name: string, contractEnd: ?string} */
    public function toArray(): array
    {
        return ['id' => $this->id->toRfc4122(), 'cabinetId' => $this->cabinet->getId()->toRfc4122(), 'name' => $this->name, 'contractEnd' => $this->contractEnd?->format('Y-m-d')];
    }
}
