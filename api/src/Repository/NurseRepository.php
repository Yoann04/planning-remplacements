<?php

namespace App\Repository;

use App\Entity\Cabinet;
use App\Entity\Nurse;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Nurse> */
class NurseRepository extends ServiceEntityRepository
{
    use OwnedRepositoryTrait;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Nurse::class);
    }

    /** @return list<Nurse> */
    public function findAllFor(User $owner): array
    {
        return $this->findBy(['owner' => $owner], ['name' => 'ASC']);
    }

    /** @return list<Nurse> */
    public function findByCabinet(Cabinet $cabinet): array
    {
        return $this->findBy(['cabinet' => $cabinet], ['name' => 'ASC']);
    }

    /**
     * Rappels à envoyer : contrats qui se terminent entre aujourd'hui et aujourd'hui + $days (inclus),
     * pour lesquels l'e-mail n'est pas encore parti.
     *
     * @return list<Nurse>
     */
    public function findContractsToRemind(\DateTimeImmutable $today, int $days): array
    {
        $rows = $this->createQueryBuilder('n')
            ->join('n.cabinet', 'c')->addSelect('c')->join('n.owner', 'o')->addSelect('o')
            ->andWhere('n.contractEnd BETWEEN :f AND :t')
            ->setParameter('f', $today, \Doctrine\DBAL\Types\Types::DATE_IMMUTABLE)
            ->setParameter('t', $today->modify("+$days days"), \Doctrine\DBAL\Types\Types::DATE_IMMUTABLE)
            ->orderBy('n.contractEnd')->getQuery()->getResult();

        return array_values(array_filter($rows, static fn (Nurse $n) => !$n->isReminded()));
    }
}
