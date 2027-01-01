<?php

namespace App\Repository\Refueling;

use App\Entity\Refueling\Refueling;
use App\Entity\User\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\ORM\QueryBuilder;
use App\Entity\Bike\Bike;

/**
 * @method Refueling|null find($id, $lockMode = null, $lockVersion = null)
 * @method Refueling|null findOneBy(array $criteria, array $orderBy = null)
 * @method Refueling[]    findAll()
 * @method Refueling[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class RefuelingRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
    	parent::__construct($registry, Refueling::class);
    }
    
    public function getQuery(): QueryBuilder
    {
    	return $this->createQueryBuilder('t')
    	->addSelect('t')
    	->orderBy('t.datetime', 'DESC');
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
    		->andwhere('t.datetime >= :from')
    		->setParameter('from', date('Y-m-d H:i:s', $from));
    	}
    	
    	if($to)
    	{
    		$qb
    		->andWhere('t.datetime <= :to')
    		->setParameter('to', date('Y-m-d H:i:s', $to));
    	}
    	
    	if($bikeId)
    	{
    		
    		$qb->andWhere('t.bike = :bikeid')
    		->setParameter('bikeid', $bikeId);
    	}
    	$qb->orderBy('t.datetime', $order);
    	$qb->addOrderBy('t.odometer', $order);
    	
    	return $qb;
    }

    /**
     * The year of the oldest entry of the user, for the filter above the list.
     */
    public function getFirstYear(User $user): ?int
    {
        $first = $this->getFilteredQuery(null, null, null, $user, 'ASC')
            ->select('t.datetime')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $first === null ? null : (int) $first['datetime']->format('Y');
    }

    /**
     * Litres and money of every month that the shown refuellings fall in. A
     * month counts as a whole, also what is on another page of the list, as
     * far as the filter allows.
     *
     * @param iterable<Refueling> $shown
     * @return array<string, array{litres: float, paid: float, withoutEuros: array<string, int>}> by month, 2026-12; what
     *         was paid is in euros, and how many are not in it is told by the currency they were paid in
     */
    public function getMonthlyTotals($from, $to, $bikeId, User $user, iterable $shown): array
    {
        $months = [];
        foreach ($shown as $refueling) {
            $months[] = $refueling->getMonth();
        }
        if ($months === []) {
            return [];
        }

        $rows = $this->getFilteredQuery($from, $to, $bikeId, $user)
            ->select('t.datetime, t.fuelQuantity, t.price, t.paidCurrency')
            ->andWhere('t.datetime >= :firstMonth')
            ->andWhere('t.datetime < :monthAfter')
            ->setParameter('firstMonth', new \DateTime(min($months).'-01'))
            ->setParameter('monthAfter', (new \DateTime(max($months).'-01'))->modify('+1 month'))
            ->getQuery()
            ->getArrayResult();

        $totals = array_fill_keys($months, ['litres' => 0.0, 'paid' => 0.0, 'withoutEuros' => []]);
        foreach ($rows as $row) {
            $month = $row['datetime']->format('Y-m');
            if (isset($totals[$month])) {
                $totals[$month]['litres'] += (float) $row['fuelQuantity'];
                $totals[$month]['paid'] += (float) $row['price'];
                if ($row['price'] === null) {
                    $totals[$month]['withoutEuros'][$row['paidCurrency']] = ($totals[$month]['withoutEuros'][$row['paidCurrency']] ?? 0) + 1;
                }
            }
        }

        return $totals;
    }

    /**
     * How often each vehicle of the user was refuelled since that day. One that was not is left out.
     *
     * @return array<string, int> by the id of the vehicle
     */
    public function countByVehicleSince(User $user, \DateTimeInterface $since): array
    {
        $rows = $this->createQueryBuilder('t')
            ->select('b.id AS vehicle, COUNT(t.id) AS times')
            ->join('t.bike', 'b')
            ->where('b.owner = :user')
            ->andWhere('t.datetime >= :since')
            ->setParameter('user', $user->getId())
            ->setParameter('since', $since)
            ->groupBy('b.id')
            ->getQuery()
            ->getArrayResult();

        $times = [];
        foreach ($rows as $row) {
            $times[(string) $row['vehicle']] = (int) $row['times'];
        }

        return $times;
    }
}
