<?php

namespace App\Controller;

use App\Dto\ZoneInput;
use App\Enum\VacationZone;
use App\Repository\SchoolHolidayRepository;
use App\Service\PlanningSnapshot;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

/**
 * La connexion elle-même (POST /api/login → jeton JWT) est assurée par le pare-feu Symfony (json_login + Lexik JWT).
 */
#[Route('/api')]
final class AccountController extends ApiController
{
    /**
     * Public. demo = instance de démonstration (bandeau « Démo : données fictives ») ; sur une démo seulement,
     * demoEmail et demoPassword = identifiants du compte de démo (données fictives), pré-remplis sur l'écran de connexion :
     * le visiteur n'a qu'à toucher « Se connecter ». Jamais envoyés hors démo.
     */
    #[Route('/health', methods: ['GET'])]
    public function health(
        #[Autowire('%env(bool:APP_DEMO)%')] bool $demo,
        #[Autowire('%env(default::DEMO_EMAIL)%')] ?string $demoEmail,
        #[Autowire('%env(default::DEMO_PASSWORD)%')] ?string $demoPassword,
        \App\Account\AccountMailer $mailer,
    ): JsonResponse {
        // accountEmails : les e-mails de compte partent-ils ? Sinon l'écran de connexion dit de demander à l'administrateur.
        $out = ['status' => 'ok', 'demo' => $demo, 'accountEmails' => $mailer->enabled()];
        if ($demo && $demoEmail) {
            $out['demoEmail'] = mb_strtolower(trim($demoEmail));
            if ($demoPassword) {
                $out['demoPassword'] = $demoPassword;
            }
        }

        return $this->json($out);
    }

    /** Tout le planning de l'utilisatrice connectée (chargé à l'ouverture de l'application). */
    #[Route('/planning', methods: ['GET'])]
    public function planning(PlanningSnapshot $snapshot): JsonResponse
    {
        return $this->json($snapshot->of($this->me()));
    }

    #[Route('/me', methods: ['PATCH'])]
    public function updateZone(#[MapRequestPayload] ZoneInput $input, EntityManagerInterface $em): JsonResponse
    {
        $this->me()->setVacationZone(VacationZone::from($input->zone));
        $em->flush();

        return $this->withPlanning();
    }

    /** Vacances scolaires de toutes les zones (le front filtre selon le réglage). */
    #[Route('/holidays', methods: ['GET'])]
    public function holidays(SchoolHolidayRepository $repo): JsonResponse
    {
        return $this->json(array_map(static fn ($h) => $h->toArray(), $repo->findAllOrdered()));
    }
}
