<?php

namespace App\Controller;

use App\Account\AccountService;
use App\Security\TokenService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Mon compte (connectée) : informations, mot de passe, adresse, export, suppression. Réseau obligatoire. */
#[Route('/api/me')]
final class MeController extends ApiController
{
    public function __construct(private readonly AccountService $accounts, private readonly TokenService $tokens)
    {
    }

    #[Route('', methods: ['GET'])]
    public function show(): JsonResponse
    {
        $u = $this->me();

        return $this->json(['email' => $u->getEmail(), 'verified' => $u->isEmailVerified(), 'pendingEmail' => $u->getPendingEmail(), 'createdAt' => $u->getCreatedAt()->format('Y-m-d')]);
    }

    /** Nouveau mot de passe : les autres appareils sont déconnectés, celui-ci reste connecté. */
    #[Route('/password', methods: ['PUT'])]
    public function password(Request $request): JsonResponse
    {
        $in = $this->body($request);
        $this->accounts->changePassword($this->me(), $in['current'], $in['password']);
        $r = new JsonResponse(['token' => $this->tokens->access($this->me()), 'message' => 'Mot de passe changé. Vos autres appareils devront se reconnecter.']);
        $r->headers->setCookie($this->tokens->start($this->me(), true, $request));

        return $r;
    }

    #[Route('/email', methods: ['PUT'])]
    public function email(Request $request): JsonResponse
    {
        $in = $this->body($request);
        $this->accounts->requestEmailChange($this->me(), $in['current'], $in['email']);

        return $this->json(['message' => 'Un lien de confirmation vient de partir à la nouvelle adresse. Elle sera utilisée après le clic sur ce lien.'], 202);
    }

    /** Toutes ses données dans un fichier JSON lisible. */
    #[Route('/export', methods: ['GET'])]
    public function export(): JsonResponse
    {
        $r = new JsonResponse($this->accounts->export($this->me()), 200, [], false);
        $r->setEncodingOptions(\JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        $r->headers->set('Content-Disposition', 'attachment; filename="mon-planning-'.date('Y-m-d').'.json"');

        return $r;
    }

    /** Suppression définitive du compte (mot de passe redemandé). */
    #[Route('', methods: ['DELETE'])]
    public function delete(Request $request): Response
    {
        $in = $this->body($request);
        $this->accounts->delete($this->me(), $in['current']);
        $r = new Response(null, 204);
        $r->headers->setCookie($this->tokens->clear($request));

        return $r;
    }

    /** @return array<string, string> */
    private function body(Request $request): array
    {
        $in = json_decode($request->getContent(), true);
        $out = [];
        foreach (['current', 'password', 'email'] as $k) {
            $v = \is_array($in) ? ($in[$k] ?? '') : '';
            $out[$k] = \is_string($v) ? mb_substr($v, 0, 4096) : '';
        }

        return $out;
    }
}
