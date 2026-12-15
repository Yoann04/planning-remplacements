<?php

namespace App\Controller;

use App\Dto\ContractInput;
use App\Repository\NurseRepository;
use App\Service\Dates;
use App\Service\UndoService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

/** Fin de contrat d'une infirmière (section « Contrats » de la fiche d'un cabinet). Annulable. */
#[Route('/api/nurses')]
final class NurseController extends ApiController
{
    public function __construct(private readonly NurseRepository $nurses, private readonly EntityManagerInterface $em, private readonly UndoService $undo)
    {
    }

    #[Route('/{id}/contract', methods: ['PUT'])]
    public function contract(string $id, #[MapRequestPayload] ContractInput $in): JsonResponse
    {
        $user = $this->me();
        $nurse = $this->found($this->nurses->findOwned($user, $id), 'Infirmière introuvable.');
        $undoId = $this->undo->record($user, [UndoService::put($nurse)]);
        $nurse->setContractEnd($in->end ? Dates::parseStored($in->end) : null);
        $this->em->flush();

        return $this->withPlanning(['undoId' => $undoId]);
    }
}
