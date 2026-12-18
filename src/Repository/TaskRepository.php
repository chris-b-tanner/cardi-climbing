<?php

namespace App\Repository;

use App\Entity\Board;
use App\Entity\Task;
use App\Entity\TaskCost;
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
     * Tasks on any plan whose title or description contains $search (case-insensitive), open ones
     * first, then by plan and title. For the search on the Plan page.
     *
     * @return Task[]
     */
    public function search(string $search, int $limit = 100): array
    {
        $like = '%' . addcslashes($search, '%_\\') . '%';

        return $this->createQueryBuilder('t')
            ->leftJoin('t.board', 'b')->addSelect('b')
            ->leftJoin('t.milestone', 'm')->addSelect('m')
            ->leftJoin('t.assignee', 'a')->addSelect('a')
            ->andWhere('LOWER(t.title) LIKE LOWER(:q) OR LOWER(t.description) LIKE LOWER(:q)')
            ->setParameter('q', $like)
            ->addSelect("CASE WHEN t.status = 'done' THEN 1 ELSE 0 END AS HIDDEN isDone")
            ->orderBy('isDone', 'ASC')
            ->addOrderBy('b.name', 'ASC')
            ->addOrderBy('t.title', 'ASC')
            ->setMaxResults($limit)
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
            ->leftJoin('t.costs', 'cost')->addSelect('cost')
            ->andWhere('t.board = :board')->setParameter('board', $board)
            ->orderBy('t.dueDate', 'ASC')
            ->addOrderBy('t.position', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Every cost line on the board's tasks, with each task's milestone and stream, in board order
     * (milestone, then deadline). For the Budget view.
     *
     * @return TaskCost[]
     */
    public function findCostsForBoard(Board $board): array
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->select('c', 't', 'm', 's')
            ->from(TaskCost::class, 'c')
            ->join('c.task', 't')
            ->leftJoin('t.milestone', 'm')
            ->leftJoin('t.stream', 's')
            ->andWhere('t.board = :board')->setParameter('board', $board)
            ->orderBy('t.dueDate', 'ASC')
            ->addOrderBy('t.title', 'ASC')
            ->addOrderBy('c.position', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Each milestone's cost totals by funding source, over all the board's tasks (filters don't
     * apply: it's the phase's budget). Keyed by milestone id (0 = unscheduled), then source code
     * ('' = no code yet), A–Z with no-code last; amounts are 2dp strings in pounds.
     *
     * @return array<int, array<string, string>>
     */
    public function costTotalsByMilestone(Board $board): array
    {
        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(t.milestone) AS milestone', 'c.source AS source', 'SUM(c.amount) AS total')
            ->from(TaskCost::class, 'c')
            ->join('c.task', 't')
            ->andWhere('t.board = :board')->setParameter('board', $board)
            ->groupBy('milestone', 'source')
            ->getQuery()
            ->getScalarResult();

        $totals = [];
        foreach ($rows as $row) {
            $totals[(int) $row['milestone']][(string) $row['source']] = number_format((float) $row['total'], 2, '.', '');
        }
        foreach ($totals as &$bySource) {
            uksort($bySource, static fn (string $a, string $b) => ($a === '') <=> ($b === '') ?: strcmp($a, $b));
        }
        return $totals;
    }

    /**
     * The cost types already used on any plan's task costs, A–Z, suggested the same way as codes.
     *
     * @return string[]
     */
    public function findCostTypes(): array
    {
        return array_column($this->getEntityManager()->createQueryBuilder()
            ->select('DISTINCT c.type')
            ->from(TaskCost::class, 'c')
            ->andWhere('c.type IS NOT NULL')
            ->orderBy('c.type', 'ASC')
            ->getQuery()
            ->getScalarResult(), 'type');
    }

    /**
     * The funding source codes already used on any plan's task costs, A–Z, so the task form can
     * suggest them and the same source keeps the same code.
     *
     * @return string[]
     */
    public function findCostSources(): array
    {
        return array_column($this->getEntityManager()->createQueryBuilder()
            ->select('DISTINCT c.source')
            ->from(TaskCost::class, 'c')
            ->andWhere('c.source IS NOT NULL')
            ->orderBy('c.source', 'ASC')
            ->getQuery()
            ->getScalarResult(), 'source');
    }
}
