<?php

namespace App\Security;

/**
 * Règles des mots de passe (recommandations OWASP / ANSSI) : au moins 12 caractères, pas de règle de composition
 * (majuscules, chiffres… imposés), mais refus des mots de passe très courants, trop répétitifs ou contenant l'adresse.
 * Aucun service extérieur n'est interrogé (la liste est dans config/mots-de-passe-courants.txt).
 */
final class PasswordPolicy
{
    public const MIN = 12;
    /** Limite haute de Symfony (au-delà, le hachage refuse). */
    public const MAX = 4096;

    /** @var array<string, true>|null */
    private ?array $common = null;

    public function __construct(private readonly string $listFile = __DIR__.'/../../config/mots-de-passe-courants.txt')
    {
    }

    /** Message à afficher si le mot de passe ne convient pas, null s'il convient. */
    public function problem(string $password, ?string $email = null): ?string
    {
        if (mb_strlen($password) < self::MIN) {
            return 'Le mot de passe doit faire au moins '.self::MIN.' caractères.';
        }
        if (\strlen($password) > self::MAX) {
            return 'Mot de passe trop long.';
        }
        $lower = mb_strtolower($password);
        if (isset($this->common()[$lower]) || \count(array_unique(mb_str_split($lower))) < 4) {
            return 'Ce mot de passe est trop courant ou trop simple. Une phrase de quelques mots est plus sûre et plus facile à retenir.';
        }
        $local = $email ? mb_strtolower(explode('@', $email)[0]) : '';
        if (mb_strlen($local) >= 4 && str_contains($lower, $local)) {
            return 'Le mot de passe ne doit pas contenir votre adresse e-mail.';
        }

        return null;
    }

    /** @return array<string, true> */
    private function common(): array
    {
        if (null === $this->common) {
            $lines = is_file($this->listFile) ? file($this->listFile, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES) : [];
            $this->common = array_fill_keys(array_map(static fn ($l) => mb_strtolower(trim($l)), array_filter($lines, static fn ($l) => !str_starts_with($l, '#'))), true);
        }

        return $this->common;
    }
}
