<?php

namespace App\Repository;

use App\Entity\Board;
use App\Entity\Task;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Task>
 */
class TaskRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Task::class);
    }

    /**
     * Every task assigned to $user — and, with $includeInvolved, every task they're a linked person
     * on — on any board or none, soonest deadline first (no deadline last).
     *
     * @return Task[]
     */
    public function findAssignedTo(User $user, bool $includeInvolved = false): array
    {
        return $this->createQueryBuilder('t')
            ->leftJoin('t.board', 'b')->addSelect('b')
            ->leftJoin('t.milestone', 'm')->addSelect('m')
            ->leftJoin('t.stream', 's')->addSelect('s')
            ->leftJoin('t.tags', 'tag')->addSelect('tag')
            ->leftJoin('t.dependsOn', 'dep')->addSelect('dep')
            ->leftJoin('t.contacts', 'c')->addSelect('c')
            ->andWhere($includeInvolved ? 't.assignee = :user OR :user MEMBER OF t.contacts' : 't.assignee = :user')
            ->setParameter('user', $user)
            ->addSelect('CASE WHEN t.dueDate IS NULL THEN 1 ELSE 0 END AS HIDDEN noDue')
            ->orderBy('noDue', 'ASC')
            ->addOrderBy('t.dueDate', 'ASC')
            ->addOrderBy('t.position', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Every task on $board, with what the board needs to draw them loaded up front.
     *
     * @return Task[]
     */
    public function findForBoard(Board $board): array
    {
        return $this->createQueryBuilder('t')
            ->leftJoin('t.tags', 'tag')->addSelect('tag')
            ->leftJoin('t.assignee', 'a')->addSelect('a')
            ->leftJoin('t.dependsOn', 'dep')->addSelect('dep')
            ->leftJoin('t.dependents', 'next')->addSelect('next')
            ->leftJoin('t.contacts', 'c')->addSelect('c')
            ->andWhere('t.board = :board')->setParameter('board', $board)
            ->orderBy('t.dueDate', 'ASC')
            ->addOrderBy('t.position', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
