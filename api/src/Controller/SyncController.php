<?php

namespace App\Controller;

use App\Sync\SyncService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/** Mode hors connexion : envoi des modifications faites sur l'appareil, puis récupération des changements. */
#[Route('/api/sync')]
final class SyncController extends ApiController
{
    public function __construct(private readonly SyncService $sync)
    {
    }

    /** {"ops": [{opId, at, type, action, id, data}, …]} → {"results": [{opId, status, error?}, …]} dans le même ordre. */
    #[Route('', methods: ['POST'])]
    public function push(Request $request): JsonResponse
    {
        $body = json_decode($request->getContent(), true);
        $ops = \is_array($body) ? ($body['ops'] ?? null) : null;
        if (!\is_array($ops) || !array_is_list($ops)) {
            return $this->json(['error' => 'Requête invalide.'], 400);
        }
        if (\count($ops) > SyncService::MAX_OPS) {
            return $this->json(['error' => 'Trop de modifications en une fois.'], 413);
        }

        return $this->json(['results' => $this->sync->push($this->me(), $ops)]);
    }

    /** ?since=<numéro> → {rev, more, changes: [{t, id, d}]} ou {reset: true} (tout recharger). */
    #[Route('/changes', methods: ['GET'])]
    public function changes(Request $request): JsonResponse
    {
        $since = $request->query->get('since', '0');
        if (!ctype_digit($since)) {
            return $this->json(['error' => 'Requête invalide.'], 400);
        }

        return $this->json($this->sync->changes($this->me(), (int) $since));
    }
}
