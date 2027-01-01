<?php

namespace App\Repository\User;

use App\Entity\User\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Security\User\UserLoaderInterface;

/**
 * @method User|null find($id, $lockMode = null, $lockVersion = null)
 * @method User|null findOneBy(array $criteria, array $orderBy = null)
 * @method User[]    findAll()
 * @method User[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class UserRepository extends ServiceEntityRepository implements UserLoaderInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, User::class);
    }

    /**
     * Loads the account for sign-in. A username that matches more than one
     * account is ambiguous, so no account is returned for it.
     */
    public function loadUserByIdentifier(string $identifier): ?User
    {
        $matches = $this->createQueryBuilder('u')
            ->andWhere('u.username = :username')
            ->setParameter('username', $identifier)
            ->setMaxResults(2)
            ->getQuery()
            ->getResult();

        return 1 === \count($matches) ? $matches[0] : null;
    }

    public function isUsernameTaken(string $username, ?User $except = null): bool
    {
        $qb = $this->createQueryBuilder('u')
            ->select('COUNT(u.id)')
            ->andWhere('u.username = :username')
            ->setParameter('username', $username);

        if (null !== $except) {
            $qb->andWhere('u.id != :id')
                ->setParameter('id', $except->getId(), 'uuid');
        }

        return (int) $qb->getQuery()->getSingleScalarResult() > 0;
    }

    /**
     * The account that has this address: one that can sign in rather than one
     * that was deleted. Accounts nobody ever used, such as the one the
     * migrations write as, do not count.
     */
    public function withEmail(string $email): ?User
    {
        $accounts = $this->createQueryBuilder('u')
            ->andWhere('LOWER(u.email) = :email')
            ->andWhere('u.isActive = true OR u.updatedBy IS NOT NULL')
            ->setParameter('email', mb_strtolower($email))
            ->getQuery()
            ->getResult();
        usort($accounts, static fn (User $a, User $b): int => $b->isEnabled() <=> $a->isEnabled());

        return $accounts[0] ?? null;
    }

    /**
     * Accounts that can sign in and go by this username or address. Several can share an address.
     *
     * @return User[]
     */
    public function knownAs(string $usernameOrEmail): array
    {
        return $this->createQueryBuilder('u')
            ->andWhere('u.username = :name OR LOWER(u.email) = :email')
            ->andWhere('u.isActive = true')
            ->andWhere("u.email <> ''")
            ->setParameter('name', $usernameOrEmail)
            ->setParameter('email', mb_strtolower($usernameOrEmail))
            ->orderBy('u.username', 'ASC')
            ->setMaxResults(10)
            ->getQuery()
            ->getResult();
    }

    // /**
    //  * @return User[] Returns an array of User objects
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
    public function findOneBySomeField($value): ?User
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
