<?php

namespace App\Controller;

use App\Account\AccountService;
use App\Security\SessionEnded;
use App\Security\TokenService;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Session et compte sans être connectée : renouvellement du jeton (cookie), déconnexion, invitation, inscription,
 * mot de passe oublié, vérification d'adresse. Les routes publiques sont limitées (10 demandes par 15 minutes et par IP)
 * et n'acceptent que du JSON (avec le cookie SameSite=Strict, cela ferme la porte aux requêtes d'autres sites).
 */
#[Route('/api/auth')]
final class AuthController extends ApiController
{
    public function __construct(
        private readonly TokenService $tokens,
        private readonly AccountService $accounts,
        #[Autowire(service: 'limiter.comptes')] private readonly RateLimiterFactory $limiter,
    ) {
    }

    /** Cookie de renouvellement → nouveau jeton d'accès (et nouveau cookie). */
    #[Route('/refresh', methods: ['POST'])]
    public function refresh(Request $request): JsonResponse
    {
        $this->jsonOnly($request);
        try {
            [, $token, $cookie] = $this->tokens->refresh($request);
        } catch (SessionEnded) {
            $r = new JsonResponse(['error' => 'Session expirée : reconnectez-vous.'], 401);
            $r->headers->setCookie($this->tokens->clear($request));

            return $r;
        }
        $r = new JsonResponse(['token' => $token]);
        $r->headers->setCookie($cookie);

        return $r;
    }

    /** Déconnexion de cet appareil. */
    #[Route('/logout', methods: ['POST'])]
    public function logout(Request $request): Response
    {
        $this->jsonOnly($request);
        $r = new Response(null, 204);
        $r->headers->setCookie($this->tokens->end($request));

        return $r;
    }

    /** Connexion ouverte avant le 15/12/2026 (ancien jeton de 30 jours) : reçoit un cookie de renouvellement. */
    #[Route('/session', methods: ['POST'])]
    public function session(Request $request): JsonResponse
    {
        $this->jsonOnly($request);
        $r = new JsonResponse(['token' => $this->tokens->access($this->me())]);
        $r->headers->setCookie($this->tokens->start($this->me(), true, $request));

        return $r;
    }

    /** « Se déconnecter de tous les appareils ». */
    #[Route('/logout-all', methods: ['POST'])]
    public function logoutAll(Request $request): Response
    {
        $this->jsonOnly($request);
        $this->tokens->revokeAll($this->me());
        $r = new Response(null, 204);
        $r->headers->setCookie($this->tokens->clear($request));

        return $r;
    }

    #[Route('/invitation', methods: ['POST'])]
    public function invitation(Request $request): JsonResponse
    {
        $in = $this->input($request);

        return $this->json(['email' => $this->accounts->invitation($this->str($in, 'token'))]);
    }

    /** Inscription avec une invitation : le compte est créé et ouvert sur cet appareil. */
    #[Route('/signup', methods: ['POST'])]
    public function signup(Request $request): JsonResponse
    {
        $in = $this->input($request);
        $user = $this->accounts->signup($this->str($in, 'token'), $this->str($in, 'email'), $this->str($in, 'password'));
        $r = new JsonResponse(['token' => $this->tokens->access($user), 'email' => $user->getEmail()], 201);
        $r->headers->setCookie($this->tokens->start($user, false !== ($in['remember'] ?? true), $request));

        return $r;
    }

    /** Même réponse que l'adresse ait un compte ou non. */
    #[Route('/forgot', methods: ['POST'])]
    public function forgot(Request $request): JsonResponse
    {
        $this->accounts->requestReset($this->str($this->input($request), 'email'));

        return $this->json(['message' => 'Si un compte existe avec cette adresse, un e-mail vient de partir. Pensez à regarder dans les indésirables.'], 202);
    }

    #[Route('/reset', methods: ['POST'])]
    public function reset(Request $request): JsonResponse
    {
        $in = $this->input($request);
        $this->accounts->reset($this->str($in, 'token'), $this->str($in, 'password'));

        return $this->json(['message' => 'Mot de passe changé. Connectez-vous avec le nouveau.']);
    }

    #[Route('/verify', methods: ['POST'])]
    public function verify(Request $request): JsonResponse
    {
        return $this->json(['email' => $this->accounts->verify($this->str($this->input($request), 'token'))]);
    }

    /** Corps JSON d'une route publique, après le contrôle du nombre de demandes. */
    private function input(Request $request): array
    {
        $this->jsonOnly($request);
        if (!$this->limiter->create($request->getClientIp() ?? 'inconnue')->consume()->isAccepted()) {
            throw new \Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException(900);
        }
        $in = json_decode($request->getContent(), true);

        return \is_array($in) ? $in : [];
    }

    private function str(array $in, string $key): string
    {
        $v = $in[$key] ?? '';

        return \is_string($v) ? mb_substr($v, 0, 4096) : '';
    }

    private function jsonOnly(Request $request): void
    {
        if ('json' !== $request->getContentTypeFormat()) {
            throw new \Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException('JSON attendu.');
        }
    }
}
