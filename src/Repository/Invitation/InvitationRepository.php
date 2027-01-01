<?php

namespace App\Repository\Invitation;

use App\Entity\Invitation\Invitation;
use App\Entity\Workshop\Workshop;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Invitation>
 */
class InvitationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Invitation::class);
    }

    /**
     * The one whose link ends with this code.
     */
    public function withCode(string $code): ?Invitation
    {
        return $this->findOneBy(['codeHash' => Invitation::hash($code)]);
    }

    /**
     * Who has been invited and has not answered yet, the latest first.
     *
     * @param Workshop|null $workshop null for the invitations to BikeLog
     *
     * @return list<Invitation>
     */
    public function waiting(?Workshop $workshop): array
    {
        return $this->from($workshop)
            ->orderBy('i.expiresOn', 'DESC')
            ->addOrderBy('i.email', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function waitingFor(string $email, ?Workshop $workshop): ?Invitation
    {
        return $this->from($workshop)
            ->andWhere('LOWER(i.email) = :email')
            ->setParameter('email', mb_strtolower($email))
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Takes it out of the database. Of two requests at the same time, only one gets it.
     *
     * @return bool false when it was no longer there
     */
    public function take(Invitation $invitation): bool
    {
        return $this->getEntityManager()
            ->createQuery('DELETE FROM '.Invitation::class.' i WHERE i.id = :id')
            ->setParameter('id', $invitation->getId(), 'uuid')
            ->execute() === 1;
    }

    /**
     * The address of somebody who never answered is not kept for ever.
     */
    public function forgetExpiredBefore(DateTimeImmutable $day): void
    {
        $this->getEntityManager()
            ->createQuery('DELETE FROM '.Invitation::class.' i WHERE i.expiresOn < :day')
            ->setParameter('day', $day, Types::DATETIME_IMMUTABLE)
            ->execute();
    }

    private function from(?Workshop $workshop): QueryBuilder
    {
        $query = $this->createQueryBuilder('i');

        return $workshop === null
            ? $query->where('i.workshop IS NULL')
            : $query->where('i.workshop = :workshop')->setParameter('workshop', $workshop->getId(), 'uuid');
    }
}
