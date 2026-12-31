<?php
namespace App\Repository\ServicePlan;

use App\Entity\ServicePlan\PlanLine;
use App\Entity\Task\Task;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 *
 * @method PlanLine|null find($id, $lockMode = null, $lockVersion = null)
 * @method PlanLine|null findOneBy(array $criteria, array $orderBy = null)
 * @method PlanLine[] findAll()
 * @method PlanLine[] findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class PlanLineRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PlanLine::class);
    }

    /**
     * How many plan lines use each task, by task id.
     *
     * @return int[]
     */
    public function countByTask(): array
    {
        $rows = $this->createQueryBuilder('l')
            ->select('IDENTITY(l.task) AS task, COUNT(l.id) AS uses')
            ->groupBy('l.task')
            ->getQuery()
            ->getArrayResult();

        $counts = [];
        foreach ($rows as $row) {
            $counts[(string) $row['task']] = (int) $row['uses'];
        }

        return $counts;
    }

    public function countForTask(Task $task): int
    {
        return (int) $this->createQueryBuilder('l')
            ->select('COUNT(l.id)')
            ->where('l.task = :task')
            ->setParameter('task', $task)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
