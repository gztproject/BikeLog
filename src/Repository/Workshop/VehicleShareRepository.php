<?php

namespace App\Repository\Workshop;

use App\Entity\Bike\Bike;
use App\Entity\User\User;
use App\Entity\Workshop\VehicleShare;
use App\Entity\Workshop\Workshop;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<VehicleShare>
 */
class VehicleShareRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, VehicleShare::class);
    }

    public function between(Bike $bike, Workshop $workshop): ?VehicleShare
    {
        return $this->findOneBy(['bike' => $bike, 'workshop' => $workshop]);
    }

    /**
     * The vehicles a workshop looks after. The ones of an account that was
     * switched off are left out.
     *
     * @return list<VehicleShare>
     */
    public function withWorkshop(Workshop $workshop): array
    {
        return $this->createQueryBuilder('s')
            ->join('s.bike', 'b')->addSelect('b')
            ->join('b.owner', 'o')->addSelect('o')
            ->where('s.workshop = :workshop')
            ->andWhere('o.isActive = true')
            ->setParameter('workshop', $workshop->getId(), 'uuid')
            ->orderBy('o.lastName')->addOrderBy('o.firstName')->addOrderBy('b.nickname')
            ->getQuery()
            ->getResult();
    }

    /**
     * Who sees the service book of a vehicle.
     *
     * @return list<VehicleShare>
     */
    public function ofVehicle(Bike $bike): array
    {
        return $this->createQueryBuilder('s')
            ->join('s.workshop', 'w')->addSelect('w')
            ->where('s.bike = :bike')
            ->setParameter('bike', $bike->getId(), 'uuid')
            ->orderBy('w.name')
            ->getQuery()
            ->getResult();
    }

    /**
     * What one rider shares with a workshop.
     *
     * @return list<VehicleShare>
     */
    public function ofRider(User $rider, Workshop $workshop): array
    {
        return $this->createQueryBuilder('s')
            ->join('s.bike', 'b')->addSelect('b')
            ->where('s.workshop = :workshop')
            ->andWhere('b.owner = :rider')
            ->setParameter('workshop', $workshop->getId(), 'uuid')
            ->setParameter('rider', $rider->getId(), 'uuid')
            ->getQuery()
            ->getResult();
    }
}
