<?php

namespace App\Repository\PumpStop;

use App\Entity\PumpStop\PumpStop;
use App\Entity\Refueling\Refueling;
use App\Entity\User\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @method PumpStop|null find($id, $lockMode = null, $lockVersion = null)
 */
class PumpStopRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PumpStop::class);
    }

    public function ofRefuelling(Refueling $refueling): ?PumpStop
    {
        return $this->createQueryBuilder('s')
            ->join('s.turns', 't')
            ->where('t.refueling = :refueling')
            ->setParameter('refueling', $refueling->getId(), 'uuid')
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * @return list<PumpStop> that did not become refuellings yet, the oldest first
     */
    public function waitingOf(User $user): array
    {
        return $this->createQueryBuilder('s')
            ->addSelect('t')
            ->leftJoin('s.turns', 't')
            ->where('s.createdBy = :user')
            ->andWhere('s.isWaiting = true')
            ->setParameter('user', $user->getId(), 'uuid')
            ->orderBy('s.happenedOn', 'ASC')
            ->addOrderBy('s.createdOn', 'ASC')
            ->addOrderBy('t.position', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
