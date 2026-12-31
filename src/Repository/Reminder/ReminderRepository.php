<?php
namespace App\Repository\Reminder;

use App\Entity\Reminder\Reminder;
use App\Entity\User\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @method Reminder|null find($id, $lockMode = null, $lockVersion = null)
 * @method Reminder[] findAll()
 */
class ReminderRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Reminder::class);
    }

    /**
     * Every reminder on the vehicles of one owner.
     *
     * @param User $owner
     * @return Reminder[]
     */
    public function findForOwner(User $owner): array
    {
        return $this->createQueryBuilder('r')
            ->addSelect('b')
            ->join('r.bike', 'b')
            ->where('b.owner = :owner')
            ->setParameter('owner', $owner->getId(), 'uuid')
            ->orderBy('r.title', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
