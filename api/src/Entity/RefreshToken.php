<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Jeton de renouvellement (cookie HttpOnly, voir Security\TokenService). Seule son empreinte SHA-256 est enregistrée.
 * Rotation : chaque utilisation le remplace par un nouveau de la même « famille ». Réutiliser un jeton déjà remplacé
 * alors que son remplaçant a servi = vol probable → toute la famille est révoquée.
 */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_refresh_hash', columns: ['token_hash'])]
#[ORM\Index(name: 'idx_refresh_family', columns: ['family'])]
class RefreshToken
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(length: 64)]
    private string $tokenHash;

    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $family;

    /** « Rester connectée » : cookie gardé 60 jours (sinon : oublié à la fermeture du navigateur, 1 jour au plus). */
    #[ORM\Column]
    private bool $remember;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $expiresAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $usedAt = null;

    #[ORM\Column(type: UuidType::NAME, nullable: true)]
    private ?Uuid $replacedBy = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $revokedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(User $user, string $tokenHash, Uuid $family, bool $remember, \DateTimeImmutable $expiresAt, \DateTimeImmutable $now)
    {
        $this->id = Uuid::v7();
        $this->user = $user;
        $this->tokenHash = $tokenHash;
        $this->family = $family;
        $this->remember = $remember;
        $this->expiresAt = $expiresAt;
        $this->createdAt = $now;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getFamily(): Uuid
    {
        return $this->family;
    }

    public function isRemember(): bool
    {
        return $this->remember;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function isUsed(): bool
    {
        return null !== $this->usedAt;
    }

    public function isRevoked(): bool
    {
        return null !== $this->revokedAt;
    }

    public function getReplacedBy(): ?Uuid
    {
        return $this->replacedBy;
    }

    public function markUsed(Uuid $replacedBy, \DateTimeImmutable $now): void
    {
        $this->usedAt = $now;
        $this->replacedBy = $replacedBy;
    }

    public function revoke(\DateTimeImmutable $now): void
    {
        $this->revokedAt ??= $now;
    }
}
