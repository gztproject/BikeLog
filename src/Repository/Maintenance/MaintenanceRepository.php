<?php

namespace App\Repository\Maintenance;

use App\Entity\Maintenance\Maintenance;
use App\Entity\User\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @method Maintenance|null find($id, $lockMode = null, $lockVersion = null)
 * @method Maintenance|null findOneBy(array $criteria, array $orderBy = null)
 * @method Maintenance[]    findAll()
 * @method Maintenance[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class MaintenanceRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
    	parent::__construct($registry, Maintenance::class);
    }
    
    public function getAllMaintenances(User $user): QueryBuilder
    {
        return $this->getFilteredQuery(null, null, null, $user);
    }
    
    public function getFilteredQuery($from, $to, $bikeId, User $user, $order = "DESC"): QueryBuilder
    {
        $qb = $this
        ->createQueryBuilder('t')
        ->addSelect('t')
        ->leftJoin ( 'App\Entity\Bike\Bike', 'b', 'WITH', 't.bike = b.id' )
        
        ->where('b.owner = :uid')
        ->setParameter('uid', $user->getId());
        
        if($from)
        {
            $qb
            ->andWhere('t.date >= :from')
            ->setParameter('from', $this->filterDay($from, 12), Types::DATE_IMMUTABLE);
        }
        
        if($to)
        {
            $qb
            ->andWhere('t.date <= :to')
            ->setParameter('to', $this->filterDay($to, -12), Types::DATE_IMMUTABLE);
        }
        
        if($bikeId)
        {
            
            $qb->andWhere('t.bike = :bikeid')
            ->setParameter('bikeid', $bikeId);
        }
        $qb->orderBy('t.date', $order);
        $qb->addOrderBy('t.odometer', $order);
        
        return $qb;
    }

    /**
     * Maintenance stores a calendar date, while the filter sends the start or the
     * end of the picked day in the browser's timezone as a Unix timestamp. Shifting
     * it to that day's noon gives the same calendar day in UTC, so the result does
     * not depend on the server's timezone.
     */
    private function filterDay($timestamp, int $hoursToNoon): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@'.((int) $timestamp + $hoursToNoon * 3600));
    }

    // /**
    //  * @return Maintenance[] Returns an array of Maintenance objects
    //  */
    /*
    public function findByExampleField($value)
    {
        return $this->createQueryBuilder('u')
            ->andWhere('u.exampleField = :val')
            ->setParameter('val', $value)
            ->orderBy('u.id', 'ASC')
            ->setMaxResults(10)
            ->getQuery()
            ->getResult()
        ;
    }
    */

    /*
    public function findOneBySomeField($value): ?Maintenance
    {
        return $this->createQueryBuilder('u')
            ->andWhere('u.exampleField = :val')
            ->setParameter('val', $value)
            ->getQuery()
            ->getOneOrNullResult()
        ;
    }
    */
}
