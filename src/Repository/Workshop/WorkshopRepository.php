<?php

namespace App\Repository\Workshop;

use App\Entity\Maintenance\Maintenance;
use App\Entity\Workshop\Workshop;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @method Workshop|null find($id, $lockMode = null, $lockVersion = null)
 * @method Workshop|null findOneBy(array $criteria, array $orderBy = null)
 * @method Workshop[]    findAll()
 * @method Workshop[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class WorkshopRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Workshop::class);
    }

    /**
     * The workshop whose address a rider has opened. None when the address
     * was replaced or taken back, or when nobody is there any more.
     */
    public function inviting(string $code): ?Workshop
    {
        $workshop = $this->findOneBy(['inviteCode' => $code]);

        return $workshop?->getOwner()->getIsActive() ? $workshop : null;
    }

    /**
     * Whether a service was recorded at the workshop or by it. It can then
     * no longer be deleted.
     */
    public function isInUse(Workshop $workshop): bool
    {
        return (int) $this->getEntityManager()
            ->createQuery('SELECT COUNT(m.id) FROM '.Maintenance::class.' m WHERE m.workshop = :workshop OR m.recordedBy = :workshop')
            ->setParameter('workshop', $workshop->getId(), 'uuid')
            ->getSingleScalarResult() > 0;
    }
}
