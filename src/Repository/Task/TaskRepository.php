<?php
namespace App\Repository\Task;

use App\Entity\MaintenanceTask\MaintenanceTask;
use App\Entity\Task\Task;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 *
 * @method Task|null find($id, $lockMode = null, $lockVersion = null)
 * @method Task|null findOneBy(array $criteria, array $orderBy = null)
 * @method Task[] findAll()
 * @method Task[] findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class TaskRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Task::class);
    }

    /**
     * Every task with its component loaded, in one query.
     *
     * @return Task[]
     */
    public function findAllWithComponents(): array
    {
        return $this->createQueryBuilder('t')
            ->leftJoin('t.component', 'c')
            ->addSelect('c')
            ->orderBy('c.name', 'ASC')
            ->addOrderBy('t.name', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Finds a task by its default name, ignoring case. Task names are unique
     * across the whole catalogue.
     *
     * @param string $name
     * @return Task|NULL
     */
    public function findOneByName(string $name): ?Task
    {
        return $this->createQueryBuilder('t')
            ->andWhere('LOWER(t.name) = :name')
            ->setParameter('name', mb_strtolower(trim($name)))
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * How many maintenance entries used each task, by task id.
     *
     * @return int[]
     */
    public function countMaintenanceUseByTask(): array
    {
        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(mt.task) AS task, COUNT(mt.id) AS uses')
            ->from(MaintenanceTask::class, 'mt')
            ->where('mt.task IS NOT NULL')
            ->groupBy('mt.task')
            ->getQuery()
            ->getArrayResult();

        $counts = [];
        foreach ($rows as $row) {
            $counts[(string) $row['task']] = (int) $row['uses'];
        }

        return $counts;
    }
}
