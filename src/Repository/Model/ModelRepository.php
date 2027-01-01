<?php

namespace App\Repository\Model;

use App\Entity\Bike\Bike;
use App\Entity\Model\Model;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @method Model|null find($id, $lockMode = null, $lockVersion = null)
 * @method Model|null findOneBy(array $criteria, array $orderBy = null)
 * @method Model[]    findAll()
 * @method Model[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class ModelRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
    	parent::__construct($registry, Model::class);
    }

    /**
     * How many vehicles there are of each model that has any.
     *
     * @return array<string, int> by the id of the model
     */
    public function countVehicles(): array
    {
        $rows = $this->getEntityManager()->createQuery('SELECT IDENTITY(b.model) AS model, COUNT(b.id) AS vehicles FROM '.Bike::class.' b WHERE b.model IS NOT NULL GROUP BY b.model')->getArrayResult();
        $counts = [];
        foreach ($rows as $row) {
            $counts[(string) $row['model']] = (int) $row['vehicles'];
        }

        return $counts;
    }

    // /**
    //  * @return Model[] Returns an array of Model objects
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
    public function findOneBySomeField($value): ?Model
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
