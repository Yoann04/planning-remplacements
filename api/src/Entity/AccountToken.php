<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Jeton à usage unique envoyé par lien : invitation (créée par l'administrateur), réinitialisation du mot de passe,
 * vérification d'une adresse e-mail. Seule son empreinte SHA-256 est enregistrée ; il expire et ne sert qu'une fois.
 */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_account_token_hash', columns: ['token_hash'])]
class AccountToken
{
    public const INVITATION = 'invitation';
    public const RESET = 'reset';
    public const VERIFY = 'verify';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\Column(length: 12)]
    private string $type;

    #[ORM\Column(length: 64)]
    private string $tokenHash;

    /** Compte concerné (réinitialisation, vérification) ; vide pour une invitation. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?User $user;

    /** Invitation : adresse prévue (facultative) ; vérification : adresse à vérifier. */
    #[ORM\Column(length: 180, nullable: true)]
    private ?string $email;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $expiresAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $usedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(string $type, string $tokenHash, ?User $user, ?string $email, \DateTimeImmutable $expiresAt, \DateTimeImmutable $now)
    {
        $this->id = Uuid::v7();
        $this->type = $type;
        $this->tokenHash = $tokenHash;
        $this->user = $user;
        $this->email = null === $email ? null : User::normalize($email);
        $this->expiresAt = $expiresAt;
        $this->createdAt = $now;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function isUsable(\DateTimeImmutable $now): bool
    {
        return null === $this->usedAt && $this->expiresAt > $now;
    }

    public function isUsed(): bool
    {
        return null !== $this->usedAt;
    }

    public function markUsed(\DateTimeImmutable $now): void
    {
        $this->usedAt = $now;
    }
}
