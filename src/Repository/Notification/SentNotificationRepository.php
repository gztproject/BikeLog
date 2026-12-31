<?php

namespace App\Repository\Notification;

use App\Entity\Notification\SentNotification;
use App\Entity\User\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SentNotification>
 */
class SentNotificationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SentNotification::class);
    }

    /**
     * What a user was already told about, of one kind.
     *
     * @return array<string, true> keyed by reference
     */
    public function referencesFor(User $user, string $kind): array
    {
        $rows = $this->createQueryBuilder('n')
            ->select('n.reference')
            ->where('n.user = :user')
            ->andWhere('n.kind = :kind')
            ->setParameter('user', $user->getId(), 'uuid')
            ->setParameter('kind', $kind)
            ->getQuery()
            ->getScalarResult();

        return array_fill_keys(array_column($rows, 'reference'), true);
    }

    public function wasSent(User $user, string $kind, string $reference): bool
    {
        return isset($this->referencesFor($user, $kind)[$reference]);
    }
}
