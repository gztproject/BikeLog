<?php

namespace App\Repository\Maintenance;

use App\Entity\Bike\Bike;
use App\Entity\Maintenance\Maintenance;
use App\Entity\User\User;
use App\Entity\Workshop\Workshop;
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
     * What was done at a workshop, by vehicle, the latest first.
     *
     * @return array<string, array{bike: Bike, services: list<Maintenance>}> by the id of the vehicle
     */
    public function atWorkshop(Workshop $workshop): array
    {
        $services = $this->createQueryBuilder('m')
            ->join('m.bike', 'b')->addSelect('b')
            ->join('b.owner', 'o')->addSelect('o')
            ->leftJoin('m.maintenanceTasks', 'd')->addSelect('d')
            ->leftJoin('d.task', 't')->addSelect('t')
            ->where('m.workshop = :workshop')
            ->setParameter('workshop', $workshop->getId(), 'uuid')
            ->orderBy('m.date', 'DESC')->addOrderBy('m.odometer', 'DESC')->addOrderBy('m.id', 'DESC')
            ->getQuery()
            ->getResult();

        $vehicles = [];
        foreach ($services as $service) {
            $id = $service->getBike()->getId()->toString();
            $vehicles[$id] ??= ['bike' => $service->getBike(), 'services' => []];
            $vehicles[$id]['services'][] = $service;
        }

        return $vehicles;
    }

    /**
     * Every service of a vehicle, the oldest first, with its tasks, its
     * workshop and its receipts read along.
     *
     * @return Maintenance[]
     */
    public function findForBook(Bike $bike): array
    {
        return $this->createQueryBuilder('m')
            ->leftJoin('m.maintenanceTasks', 'd')->addSelect('d')
            ->leftJoin('d.task', 't')->addSelect('t')
            ->leftJoin('m.workshop', 'w')->addSelect('w')
            ->leftJoin('m.receipts', 'r')->addSelect('r')
            ->where('m.bike = :bike')
            ->setParameter('bike', $bike->getId(), 'uuid')
            ->orderBy('m.date', 'ASC')
            ->addOrderBy('m.odometer', 'ASC')
            ->addOrderBy('m.createdOn', 'ASC')
            ->addOrderBy('r.createdOn', 'ASC')
            ->addOrderBy('r.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * The year of the oldest entry of the user, for the filter above the list.
     */
    public function getFirstYear(User $user): ?int
    {
        $first = $this->getFilteredQuery(null, null, null, $user, 'ASC')
            ->select('t.date')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $first === null ? null : (int) $first['date']->format('Y');
    }

    /**
     * How many services there were in every year that the shown ones fall in,
     * and what they cost. A year counts as a whole, also what is on another
     * page of the list, as far as the filter allows.
     *
     * @param iterable<Maintenance> $shown
     * @return array<int, array{services: int, paid: float}> by year
     */
    public function getYearlyTotals($from, $to, $bikeId, User $user, iterable $shown): array
    {
        $years = [];
        foreach ($shown as $maintenance) {
            $years[] = $maintenance->getYear();
        }
        if ($years === []) {
            return [];
        }

        $entries = $this->getFilteredQuery($from, $to, $bikeId, $user)
            ->addSelect('mt')
            ->leftJoin('t.maintenanceTasks', 'mt')
            ->andWhere('t.date >= :firstDay')
            ->andWhere('t.date <= :lastDay')
            ->setParameter('firstDay', new \DateTimeImmutable(min($years).'-01-01'), Types::DATE_IMMUTABLE)
            ->setParameter('lastDay', new \DateTimeImmutable(max($years).'-12-31'), Types::DATE_IMMUTABLE)
            ->getQuery()
            ->getResult();

        $totals = array_fill_keys($years, ['services' => 0, 'paid' => 0.0]);
        foreach ($entries as $maintenance) {
            $year = $maintenance->getYear();
            if (isset($totals[$year])) {
                ++$totals[$year]['services'];
                $totals[$year]['paid'] += $maintenance->getTotalCost();
            }
        }

        return $totals;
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
