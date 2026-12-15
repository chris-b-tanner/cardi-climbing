<?php

namespace App\Controller\Admin;

use App\Entity\Board;
use App\Entity\Stream;
use App\Entity\TaskTag;
use App\Repository\BoardRepository;
use App\Repository\TaskRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Settings > Plans: creating plans (boards) and editing their name, description, streams (rows)
 * and tags. Milestones and tasks are managed on the plan itself (AdminPlanController).
 */
#[Route('/admin/settings/plans')]
#[IsGranted('ROLE_ADMIN')]
class AdminPlanSettingsController extends AbstractController
{
    private const DEFAULT_COLOR = '#64748b';

    #[Route('', name: 'app_admin_settings_plans')]
    public function index(BoardRepository $boardRepository, TaskRepository $taskRepository): Response
    {
        $boards = $boardRepository->findBy([], ['createdAt' => 'ASC']);
        $counts = [];
        foreach ($boards as $board) {
            $counts[$board->getId()] = $taskRepository->count(['board' => $board]);
        }

        return $this->render('admin/settings/plans/index.html.twig', [
            'boards' => $boards,
            'taskCounts' => $counts,
        ]);
    }

    #[Route('/new', name: 'app_admin_settings_plan_new', methods: ['GET', 'POST'])]
    public function new(Request $request, BoardRepository $boardRepository, EntityManagerInterface $em): Response
    {
        $boards = $boardRepository->findBy([], ['createdAt' => 'ASC']);
        $error  = null;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('admin_plan_new', $request->request->get('_csrf_token'))) {
                $this->addFlash('error', 'Access denied.');
                return $this->redirectToRoute('app_admin_settings_plans');
            }

            $name = trim($request->request->get('name', ''));
            if ($name === '') {
                $error = 'Give the plan a name.';
            } elseif ($boardRepository->findOneBy(['name' => $name])) {
                $error = 'There\'s already a plan with that name.';
            } else {
                $board = (new Board($name))
                    ->setDescription(trim($request->request->get('description', '')) ?: null);
                $em->persist($board);

                // Optionally start with another plan's streams and tags (not its milestones or tasks).
                $copyFromId = (int) $request->request->get('copyFrom', 0);
                foreach ($boards as $source) {
                    if ($source->getId() !== $copyFromId) {
                        continue;
                    }
                    foreach ($source->getStreams() as $s) {
                        (new Stream($board, $s->getName()))->setColor($s->getColor())->setPosition($s->getPosition());
                    }
                    foreach ($source->getTags() as $t) {
                        (new TaskTag($board, $t->getName()))->setColor($t->getColor())->setPosition($t->getPosition());
                    }
                }

                $em->flush();
                $this->addFlash('success', sprintf('Plan "%s" created. Add its milestones and tasks from the plan itself.', $name));
                return $this->redirectToRoute('app_admin_settings_plan_edit', ['id' => $board->getId()]);
            }
        }

        return $this->render('admin/settings/plans/new.html.twig', [
            'boards' => $boards,
            'error'  => $error,
        ]);
    }

    #[Route('/{id}/edit', name: 'app_admin_settings_plan_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(Request $request, Board $board, BoardRepository $boardRepository, EntityManagerInterface $em): Response
    {
        $error = null;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('admin_plan_edit_' . $board->getId(), $request->request->get('_csrf_token'))) {
                $this->addFlash('error', 'Access denied.');
                return $this->redirectToRoute('app_admin_settings_plans');
            }

            $name = trim($request->request->get('name', ''));
            $clash = $boardRepository->findOneBy(['name' => $name]);
            if ($name === '') {
                $error = 'Give the plan a name.';
            } elseif ($clash && $clash !== $board) {
                $error = 'There\'s already a plan with that name.';
            } else {
                $board->setName($name)
                    ->setDescription(trim($request->request->get('description', '')) ?: null);

                $this->applyRows(
                    (array) $request->request->all('streams'),
                    $board->getStreams()->toArray(),
                    static fn (string $n) => new Stream($board, $n),
                    static fn (Stream $s) => $board->getStreams()->removeElement($s),
                    $em,
                );
                $this->applyRows(
                    (array) $request->request->all('tags'),
                    $board->getTags()->toArray(),
                    static fn (string $n) => new TaskTag($board, $n),
                    static fn (TaskTag $t) => $board->getTags()->removeElement($t),
                    $em,
                );

                $em->flush();
                $this->addFlash('success', 'Plan saved.');
                return $this->redirectToRoute('app_admin_settings_plan_edit', ['id' => $board->getId()]);
            }
        }

        return $this->render('admin/settings/plans/edit.html.twig', [
            'board' => $board,
            'error' => $error,
        ]);
    }

    /**
     * Applies the posted rows of a stream or tag list, in the order posted: existing rows (by id) are
     * renamed, recoloured, reordered or removed; rows without an id and with a name are added. A
     * removed stream or tag doesn't remove tasks — the database just clears it from them.
     *
     * @param array<int|string, array{id?: string, name?: string, color?: string, remove?: string}> $posted
     * @param array<int, Stream|TaskTag> $existing
     */
    private function applyRows(array $posted, array $existing, callable $create, callable $detach, EntityManagerInterface $em): void
    {
        $byId = [];
        foreach ($existing as $item) {
            $byId[$item->getId()] = $item;
        }

        $position = 0;
        foreach ($posted as $row) {
            $name  = trim((string) ($row['name'] ?? ''));
            $color = preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($row['color'] ?? '')) ? strtolower($row['color']) : self::DEFAULT_COLOR;
            $item  = isset($row['id']) ? ($byId[(int) $row['id']] ?? null) : null;

            if ($item) {
                if (!empty($row['remove']) || $name === '') {
                    $detach($item);
                    $em->remove($item);
                    continue;
                }
                $item->setName(mb_substr($name, 0, 60))->setColor($color)->setPosition($position++);
            } elseif ($name !== '') {
                $new = $create(mb_substr($name, 0, 60));
                $new->setColor($color)->setPosition($position++);
                $em->persist($new);
            }
        }
    }
}
