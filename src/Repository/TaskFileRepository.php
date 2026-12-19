<?php

namespace App\Repository;

use App\Entity\TaskFile;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<TaskFile>
 */
class TaskFileRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TaskFile::class);
    }

    /**
     * A task's files, oldest first.
     *
     * @return TaskFile[]
     */
    public function findForTask(int $taskId): array
    {
        return $this->createQueryBuilder('f')
            ->andWhere('IDENTITY(f.task) = :task')->setParameter('task', $taskId)
            ->orderBy('f.uploadedAt', 'ASC')->addOrderBy('f.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * The files on these tasks, grouped by task id, oldest first. One query for a whole board.
     *
     * @param int[] $taskIds
     * @return array<int, TaskFile[]>
     */
    public function findForTasks(array $taskIds): array
    {
        if (!$taskIds) {
            return [];
        }
        $files = $this->createQueryBuilder('f')
            ->andWhere('IDENTITY(f.task) IN (:tasks)')->setParameter('tasks', $taskIds)
            ->orderBy('f.uploadedAt', 'ASC')->addOrderBy('f.id', 'ASC')
            ->getQuery()
            ->getResult();

        $byTask = [];
        foreach ($files as $file) {
            $byTask[$file->getTask()->getId()][] = $file;
        }

        return $byTask;
    }

    /**
     * The files that came with these notes, grouped by note id.
     *
     * @param int[] $noteIds
     * @return array<int, TaskFile[]>
     */
    public function findForNotes(array $noteIds): array
    {
        if (!$noteIds) {
            return [];
        }
        $byNote = [];
        foreach ($this->createQueryBuilder('f')
            ->andWhere('IDENTITY(f.note) IN (:notes)')->setParameter('notes', $noteIds)
            ->orderBy('f.id', 'ASC')
            ->getQuery()->getResult() as $file) {
            $byNote[$file->getNote()->getId()][] = $file;
        }

        return $byNote;
    }
}
