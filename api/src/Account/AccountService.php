<?php

namespace App\Account;

use App\Entity\AccountToken;
use App\Entity\User;
use App\Exception\BusinessRuleException;
use App\Repository\UserRepository;
use App\Security\PasswordPolicy;
use App\Security\TokenService;
use App\Service\PlanningSnapshot;
use App\Service\Utc;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Comptes : invitation, inscription, vérification d'adresse, mot de passe oublié, changement de mot de passe ou d'adresse,
 * export et suppression. Les jetons envoyés par lien sont à usage unique, expirent, et seule leur empreinte est gardée.
 */
final readonly class AccountService
{
    public const INVITATION_DAYS = 7;
    public const RESET_MINUTES = 60;
    public const VERIFY_HOURS = 48;
    /** Tables contenant des données d'un compte (supprimées explicitement : SQLite n'applique pas les clés étrangères). */
    private const OWNED = ['note' => 'owner_id', 'work_day' => 'owner_id', 'rest' => 'owner_id', 'personal_event' => 'owner_id', 'nurse' => 'owner_id',
        'cabinet' => 'owner_id', 'undo_log' => 'owner_id', 'tombstone' => 'owner_id', 'sync_op' => 'owner_id', 'refresh_token' => 'user_id', 'account_token' => 'user_id'];

    public function __construct(
        private EntityManagerInterface $em,
        private UserRepository $users,
        private UserPasswordHasherInterface $hasher,
        private PasswordPolicy $policy,
        private TokenService $tokens,
        private AccountMailer $mailer,
        private PlanningSnapshot $snapshot,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /** Invitation créée par l'administrateur (app:invite). Renvoie le jeton (à mettre dans le lien), montré une seule fois. */
    public function invite(?string $email, int $days = self::INVITATION_DAYS): string
    {
        $email = null === $email ? null : User::normalize($email);
        if (null !== $email && !self::validEmail($email)) {
            throw new BusinessRuleException('Adresse e-mail invalide.');
        }

        return $this->newToken(AccountToken::INVITATION, null, $email, Utc::now($this->clock)->modify("+$days days"));
    }

    /** Invitation encore valable : renvoie l'adresse prévue (ou null si l'invitée choisit la sienne). */
    public function invitation(string $raw): ?string
    {
        return $this->usable($raw, AccountToken::INVITATION)->getEmail();
    }

    public function signup(string $raw, string $email, string $password): User
    {
        $inv = $this->usable($raw, AccountToken::INVITATION);
        $email = $inv->getEmail() ?? User::normalize($email);
        if (!self::validEmail($email)) {
            throw new BusinessRuleException('Entrez une adresse e-mail valide.');
        }
        if ($this->users->findOneBy(['email' => $email])) {
            throw new BusinessRuleException('Un compte existe déjà avec cette adresse : connectez-vous, ou utilisez « Mot de passe oublié ».');
        }
        $this->checkPassword($password, $email);
        $now = Utc::now($this->clock);
        $user = new User($email);
        $user->setPassword($this->hasher->hashPassword($user, $password));
        $this->em->persist($user);
        $inv->markUsed($now);
        if ($inv->getEmail()) {
            $user->markEmailVerified($now); // invitation envoyée par l'administrateur à cette adresse précise
        }
        $this->em->flush();
        if (!$user->isEmailVerified() && $this->mailer->enabled()) {
            $this->mailer->verification($email, $this->newToken(AccountToken::VERIFY, $user, $email, $now->modify('+'.self::VERIFY_HOURS.' hours')));
        }
        $this->logger->notice('Compte créé par invitation', ['user' => $user->getId()->toRfc4122()]);

        return $user;
    }

    /** Mot de passe oublié : même réponse que le compte existe ou non. Seulement pour une adresse vérifiée. */
    public function requestReset(string $email): void
    {
        $user = $this->users->findOneBy(['email' => User::normalize($email)]);
        if (!$user || $user->isDisabled() || !$user->isEmailVerified() || !$this->mailer->enabled()) {
            return;
        }
        $now = Utc::now($this->clock);
        $this->em->createQuery('UPDATE App\Entity\AccountToken t SET t.usedAt = :now WHERE t.user = :u AND t.type = :type AND t.usedAt IS NULL')
            ->setParameter('now', $now, 'datetime_immutable')->setParameter('u', $user->getId(), UuidType::NAME)->setParameter('type', AccountToken::RESET)->execute();
        $this->mailer->reset($user->getEmail(), $this->newToken(AccountToken::RESET, $user, null, $now->modify('+'.self::RESET_MINUTES.' minutes')));
    }

    /** Nouveau mot de passe depuis le lien reçu : toutes les sessions sont fermées. */
    public function reset(string $raw, string $password): void
    {
        $t = $this->usable($raw, AccountToken::RESET);
        $user = $t->getUser() ?? throw new BusinessRuleException('Ce lien n\'est plus valable.');
        $this->checkPassword($password, $user->getEmail());
        $user->setPassword($this->hasher->hashPassword($user, $password));
        $t->markUsed(Utc::now($this->clock));
        $this->tokens->revokeAll($user);
        $this->logger->notice('Mot de passe réinitialisé', ['user' => $user->getId()->toRfc4122()]);
    }

    /** Lien de vérification : confirme l'adresse, ou active la nouvelle adresse demandée. Renvoie l'adresse du compte. */
    public function verify(string $raw): string
    {
        $t = $this->usable($raw, AccountToken::VERIFY);
        $user = $t->getUser() ?? throw new BusinessRuleException('Ce lien n\'est plus valable.');
        $now = Utc::now($this->clock);
        if ($t->getEmail() && $t->getEmail() === $user->getPendingEmail()) {
            if ($this->users->findOneBy(['email' => $t->getEmail()])) {
                throw new BusinessRuleException('Cette adresse ne peut pas être utilisée.');
            }
            $user->changeEmail($t->getEmail());
            $this->tokens->revokeAll($user); // les jetons portent l'adresse : reconnexion avec la nouvelle
        } elseif ($t->getEmail() !== $user->getEmail()) {
            throw new BusinessRuleException('Ce lien n\'est plus valable.');
        }
        $user->markEmailVerified($now);
        $t->markUsed($now);
        $this->em->flush();

        return $user->getEmail();
    }

    public function changePassword(User $user, string $current, string $password): void
    {
        $this->checkCurrent($user, $current);
        $this->checkPassword($password, $user->getEmail());
        $user->setPassword($this->hasher->hashPassword($user, $password));
        $this->tokens->revokeAll($user); // les autres appareils devront se reconnecter
        $this->logger->notice('Mot de passe changé', ['user' => $user->getId()->toRfc4122()]);
    }

    /** Nouvelle adresse : active seulement après le clic sur le lien envoyé à cette adresse. */
    public function requestEmailChange(User $user, string $current, string $email): void
    {
        $this->checkCurrent($user, $current);
        $email = User::normalize($email);
        if (!self::validEmail($email)) {
            throw new BusinessRuleException('Entrez une adresse e-mail valide.');
        }
        if ($email === $user->getEmail()) {
            throw new BusinessRuleException("C'est déjà votre adresse.");
        }
        if (!$this->mailer->enabled()) {
            throw new BusinessRuleException("Le changement d'adresse n'est pas encore disponible. Demandez à l'administrateur.");
        }
        if ($this->users->findOneBy(['email' => $email])) {
            throw new BusinessRuleException('Cette adresse ne peut pas être utilisée.');
        }
        $user->setPendingEmail($email);
        $this->em->flush();
        $this->mailer->verification($email, $this->newToken(AccountToken::VERIFY, $user, $email, Utc::now($this->clock)->modify('+'.self::VERIFY_HOURS.' hours')));
    }

    /** Toutes ses données, lisibles (JSON). Ni mot de passe ni jeton. */
    public function export(User $user): array
    {
        $planning = $this->snapshot->of($user);
        unset($planning['rev']);

        return [
            'export' => 'Mon planning — vos données',
            'date' => Utc::now($this->clock)->format(\DATE_ATOM),
            'compte' => ['email' => $user->getEmail(), 'creeLe' => $user->getCreatedAt()->format('Y-m-d'), 'zoneVacances' => $user->getVacationZone()->value],
            'planning' => $planning,
        ];
    }

    /** Suppression définitive demandée par la titulaire (mot de passe redemandé). */
    public function delete(User $user, string $password): void
    {
        $this->checkCurrent($user, $password);
        $this->erase($user, 'Compte supprimé à la demande de sa titulaire');
    }

    /** Suppression définitive du compte et de toutes ses données, dans une transaction (aussi utilisée par app:user:delete). */
    public function erase(User $user, string $reason): void
    {
        $id = $user->getId();
        $this->em->wrapInTransaction(function () use ($id): void {
            $conn = $this->em->getConnection();
            foreach (self::OWNED as $table => $col) {
                $conn->executeStatement("DELETE FROM $table WHERE $col = ?", [$id], [UuidType::NAME]);
            }
            $conn->executeStatement('DELETE FROM app_user WHERE id = ?', [$id], [UuidType::NAME]);
        });
        $this->em->clear();
        $this->logger->notice($reason, ['user' => $id->toRfc4122()]);
    }

    public static function validEmail(string $email): bool
    {
        return mb_strlen($email) <= 180 && false !== filter_var($email, \FILTER_VALIDATE_EMAIL);
    }

    private function checkPassword(string $password, string $email): void
    {
        $problem = $this->policy->problem($password, $email);
        if ($problem) {
            throw new BusinessRuleException($problem);
        }
    }

    private function checkCurrent(User $user, string $password): void
    {
        if (!$this->hasher->isPasswordValid($user, $password)) {
            throw new BusinessRuleException('Mot de passe actuel incorrect.');
        }
    }

    private function usable(string $raw, string $type): AccountToken
    {
        $t = preg_match('/^[0-9a-f]{64}$/', $raw) ? $this->em->getRepository(AccountToken::class)->findOneBy(['tokenHash' => hash('sha256', $raw), 'type' => $type]) : null;
        if (!$t instanceof AccountToken || !$t->isUsable(Utc::now($this->clock))) {
            throw new BusinessRuleException(AccountToken::INVITATION === $type ? "Cette invitation n'est plus valable. Demandez-en une nouvelle à l'administrateur." : "Ce lien n'est plus valable. Recommencez la demande.");
        }

        return $t;
    }

    private function newToken(string $type, ?User $user, ?string $email, \DateTimeImmutable $expires): string
    {
        // Ménage au passage : liens expirés depuis plus de 30 jours.
        $this->em->createQuery('DELETE FROM App\Entity\AccountToken t WHERE t.expiresAt < :limit')
            ->setParameter('limit', Utc::now($this->clock)->modify('-30 days'), 'datetime_immutable')->execute();
        $raw = bin2hex(random_bytes(32));
        $this->em->persist(new AccountToken($type, hash('sha256', $raw), $user, $email, $expires, Utc::now($this->clock)));
        $this->em->flush();

        return $raw;
    }
}
