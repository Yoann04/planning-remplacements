<?php

namespace App\DataFixtures;

use App\Entity\User;
use App\Service\DemoSeeder;
use App\Service\Today;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Persistence\ObjectManager;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Données de développement : les mêmes données fictives que l'instance de démo (voir DemoSeeder).
 * Compte : DEMO_EMAIL (demo@planning.test par défaut), mot de passe lu dans DEMO_PASSWORD (.env.local, jamais dans git).
 *   php bin/console doctrine:fixtures:load
 */
final class AppFixtures extends Fixture
{
    public function __construct(
        private readonly UserPasswordHasherInterface $hasher,
        private readonly DemoSeeder $seeder,
        private readonly Today $today,
        #[Autowire('%env(default::DEMO_PASSWORD)%')] private readonly ?string $demoPassword,
        #[Autowire('%env(default::DEMO_EMAIL)%')] private readonly ?string $demoEmail,
    ) {
    }

    public function load(ObjectManager $om): void
    {
        if (!$this->demoPassword) {
            throw new \RuntimeException('Définissez DEMO_PASSWORD dans .env.local avant de charger les données de démonstration.');
        }
        $user = new User($this->demoEmail ?: 'demo@planning.test');
        $user->setPassword($this->hasher->hashPassword($user, $this->demoPassword));
        $om->persist($user);
        $om->flush();
        $this->seeder->seed($user, $this->today->date());
    }
}
