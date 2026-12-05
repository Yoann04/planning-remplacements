<?php

namespace App\Command;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\DemoSeeder;
use App\Service\Today;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Base des commandes de démonstration. Garde-fous :
 *  - refusées si l'instance n'est pas une démo (APP_DEMO=1 dans .env.local du serveur de démo) : jamais en production ;
 *  - ne touchent qu'au compte de démo (DEMO_EMAIL), dont le mot de passe vient de DEMO_PASSWORD (jamais dans git).
 */
abstract class DemoCommand
{
    public function __construct(
        protected readonly DemoSeeder $seeder,
        private readonly EntityManagerInterface $em,
        private readonly UserRepository $users,
        private readonly UserPasswordHasherInterface $hasher,
        protected readonly Today $today,
        #[Autowire('%env(bool:APP_DEMO)%')] private readonly bool $demo,
        #[Autowire('%env(default::DEMO_EMAIL)%')] private readonly ?string $email,
        #[Autowire('%env(default::DEMO_PASSWORD)%')] private readonly ?string $password,
    ) {
    }

    /** Compte de démo prêt (créé si besoin, mot de passe aligné sur DEMO_PASSWORD), ou null après un message d'erreur. */
    protected function demoUser(SymfonyStyle $io): ?User
    {
        if (!$this->demo) {
            $io->error("Cette instance n'est pas une démo (APP_DEMO n'est pas à 1). Rien n'a été modifié.");

            return null;
        }
        $email = mb_strtolower(trim((string) $this->email));
        if (!filter_var($email, \FILTER_VALIDATE_EMAIL)) {
            $io->error('DEMO_EMAIL manquant ou invalide.');

            return null;
        }
        if (mb_strlen((string) $this->password) < 10) {
            $io->error('DEMO_PASSWORD manquant ou trop court (10 caractères minimum), dans .env.local.');

            return null;
        }
        $user = $this->users->findOneBy(['email' => $email]) ?? new User($email);
        $user->setPassword($this->hasher->hashPassword($user, (string) $this->password));
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    protected function report(SymfonyStyle $io, User $user, array $r, string $verb): int
    {
        $io->success(sprintf('%s pour %s : %d cabinets (dont 1 en veille), %d infirmières, %s jours, %d repos, %d pense-bêtes, %d rendez-vous perso, du %s au %s.',
            $verb, $user->getEmail(), $r['cabinets'], $r['nurses'], str_replace('.', ',', (string) $r['days']), $r['rests'], $r['notes'], $r['events'], $r['from'], $r['to']));

        return 0;
    }
}
