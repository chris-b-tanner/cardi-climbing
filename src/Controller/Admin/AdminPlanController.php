<?php

namespace App\Controller\Admin;

use App\Entity\Board;
use App\Entity\Milestone;
use App\Entity\Task;
use App\Entity\TaskCost;
use App\Entity\TaskFile;
use App\Entity\User;
use App\Entity\Note;
use App\Repository\BoardRepository;
use App\Repository\NoteRepository;
use App\Repository\TaskFileRepository;
use App\Repository\TaskRepository;
use App\Repository\UserRepository;
use App\Service\TaskDiscussion;
use App\Service\TaskFileUploader;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Project plans: a board of milestones (columns) by streams (rows), with tasks in each cell
 * grouped by tag. Tasks and milestones are created and edited here; boards themselves (with their
 * streams and tags) come from `app:plan:seed` for now.
 */
#[Route('/admin/plan')]
#[IsGranted('ROLE_TEAM')]
class AdminPlanController extends AbstractController
{
    private const SEARCH_LIMIT = 100;
    private const UPDATES_PAGE = 50;

    public function __construct(private readonly NoteRepository $noteRepository) {}

    #[Route('', name: 'app_admin_plan')]
    public function index(Request $request, BoardRepository $boardRepository, TaskRepository $taskRepository): Response
    {
        $boards = $boardRepository->findBy([], ['createdAt' => 'ASC']);
        $search = $this->querySearch($request);
        if (count($boards) === 1 && $search === '') {
            return $this->redirectToRoute('app_admin_plan_board', ['id' => $boards[0]->getId()]);
        }

        // A search finds tasks on every plan; each result opens its card on its board.
        return $this->render('admin/plan/index.html.twig', [
            'boards'  => $boards,
            'search'  => $search,
            'results' => $search !== '' ? $taskRepository->search($search, self::SEARCH_LIMIT) : [],
            'limit'   => self::SEARCH_LIMIT,
        ]);
    }

    #[Route('/{id}', name: 'app_admin_plan_board', requirements: ['id' => '\d+'])]
    public function board(Request $request, Board $board, TaskRepository $taskRepository, BoardRepository $boardRepository, NoteRepository $noteRepository, TaskFileRepository $taskFileRepository): Response
    {
        [$tasks, $filters] = $this->filteredTasks($request, $board, $taskRepository);
        $filters['allBoards'] = $boardRepository->findBy([], ['createdAt' => 'ASC']);

        // Each task goes into its [milestone][stream] cell. 0 stands in for "none" on either axis,
        // and only gets a column/row if something uses it.
        $cells = [];
        foreach ($tasks as $task) {
            $cells[$task->getMilestone()?->getId() ?? 0][$task->getStream()?->getId() ?? 0][] = $task;
        }

        return $this->render('admin/plan/board.html.twig', $filters + [
            'board'          => $board,
            'cells'          => $cells,
            'hasUnscheduled' => isset($cells[0]),
            'hasNoStream'    => (bool) array_filter($cells, static fn (array $row) => isset($row[0])),
            'today'          => new \DateTimeImmutable('today'),
            'costTotals'     => $taskRepository->costTotalsByMilestone($board),
            'noteCounts'     => $noteRepository->countForTasks(array_map(static fn (Task $t) => $t->getId(), $tasks)),
            'filesByTask'    => $taskFileRepository->findForTasks(array_map(static fn (Task $t) => $t->getId(), $tasks)),
        ]);
    }

    /**
     * The plan's Updates: the latest discussion notes on all its tasks, newest first, grouped by day,
     * to catch up on the project quickly. ?phase= narrows it to one milestone ('none' for tasks not in
     * one); ?before= (a note id) pages back to older ones.
     */
    #[Route('/{id}/updates', name: 'app_admin_plan_updates', requirements: ['id' => '\d+'])]
    public function updates(Request $request, Board $board, BoardRepository $boardRepository, TaskRepository $taskRepository, TaskFileRepository $taskFileRepository): Response
    {
        $phase = (string) $request->query->get('phase', '');
        $milestoneId = $phase === 'none' ? 0 : (ctype_digit($phase) ? (int) $phase : null);
        $before = $request->query->getInt('before') ?: null;

        // One extra tells us whether there are older ones to page to.
        $notes = $this->noteRepository->findRecentForBoard($board, self::UPDATES_PAGE + 1, $before, $milestoneId);
        $hasOlder = count($notes) > self::UPDATES_PAGE;
        $notes = array_slice($notes, 0, self::UPDATES_PAGE);

        $taskIds = array_values(array_unique(array_map(static fn (Note $n) => $n->getNoteableId(), $notes)));
        $tasks = [];
        foreach ($taskIds ? $taskRepository->findBy(['id' => $taskIds]) : [] as $task) {
            $tasks[$task->getId()] = $task;
        }

        // Grouped by day, newest first (notes already are).
        $days = [];
        foreach ($notes as $note) {
            $days[$note->getCreatedAt()->format('Y-m-d')][] = $note;
        }

        return $this->render('admin/plan/updates.html.twig', [
            'board'        => $board,
            'allBoards'    => $boardRepository->findBy([], ['createdAt' => 'ASC']),
            'days'         => $days,
            'tasks'        => $tasks,
            'filesByNote'  => $taskFileRepository->findForNotes(array_map(static fn (Note $n) => $n->getId(), $notes)),
            'noteCounts'   => $this->noteRepository->countForTasks($taskIds),
            'phase'        => $phase,
            'olderBefore'  => $hasOlder && $notes ? end($notes)->getId() : null,
            'paged'        => $before !== null,
        ]);
    }

    /**
     * The plan's costs, for budgeting: totals by code (where it could be funded from) and by type
     * (what kind of spend), code × phase and code × type grids, and every cost line grouped by code.
     * Every task counts, done or not — the board's filters don't apply. ?code= and ?type= narrow the
     * line list ('-' for lines without one); the totals above always cover everything.
     */
    #[Route('/{id}/budget', name: 'app_admin_plan_budget', requirements: ['id' => '\d+'])]
    public function budget(Request $request, Board $board, TaskRepository $taskRepository, BoardRepository $boardRepository): Response
    {
        $costs = $taskRepository->findCostsForBoard($board);

        $onlyCode = $this->queryCostKey($request, 'code');
        $onlyType = $this->queryCostKey($request, 'type');

        // Everything in pence, so the sums are exact. '' is "none set"; phase 0 is "unscheduled".
        $byCode    = [];   // code => [pence, lines, tasks[id => true]]
        $byType    = [];   // type => [pence, lines, tasks[id => true]]
        $codePhase = [];   // code => milestoneId => pence
        $codeType  = [];   // code => type => pence
        $byPhase   = [];   // milestoneId => pence
        $monthCode = [];   // 'Y-m' => code => pence ('' = no date)
        $lines     = [];   // code => TaskCost[] (after ?code= / ?type=)
        $total     = 0;
        $tally = static function (array &$totals, string $key, int $pence, int $taskId): void {
            $totals[$key] ??= ['pence' => 0, 'lines' => 0, 'tasks' => []];
            $totals[$key]['pence'] += $pence;
            $totals[$key]['lines']++;
            $totals[$key]['tasks'][$taskId] = true;
        };
        foreach ($costs as $cost) {
            $pence  = (int) round((float) $cost->getAmount() * 100);
            $code   = $cost->getSource() ?? '';
            $type   = $cost->getType() ?? '';
            $taskId = $cost->getTask()->getId();
            $phase  = $cost->getTask()->getMilestone()?->getId() ?? 0;

            $tally($byCode, $code, $pence, $taskId);
            $tally($byType, $type, $pence, $taskId);
            $codePhase[$code][$phase] = ($codePhase[$code][$phase] ?? 0) + $pence;
            $codeType[$code][$type]   = ($codeType[$code][$type] ?? 0) + $pence;
            $byPhase[$phase] = ($byPhase[$phase] ?? 0) + $pence;
            $month = self::costDate($cost)?->format('Y-m') ?? '';
            $monthCode[$month][$code] = ($monthCode[$month][$code] ?? 0) + $pence;
            $total += $pence;

            if (($onlyCode === null || $onlyCode === $code) && ($onlyType === null || $onlyType === $type)) {
                $lines[$code][] = $cost;
            }
        }
        // A–Z, with "none set" last.
        $order = static fn ($a, $b) => ((string) $a === '') <=> ((string) $b === '') ?: strcmp((string) $a, (string) $b);
        uksort($byCode, $order);
        uksort($byType, $order);
        uksort($lines, $order);

        // Months in order, every month from the first to the last (an empty one still shows),
        // then "No date" last if anything has none.
        $months = [];
        $dated = array_filter(array_keys($monthCode), static fn ($k) => $k !== '');
        if ($dated) {
            $at  = new \DateTimeImmutable(min($dated) . '-01');
            $end = new \DateTimeImmutable(max($dated) . '-01');
            for (; $at <= $end; $at = $at->modify('+1 month')) {
                $months[$at->format('Y-m')] = $at;
            }
        }
        if (isset($monthCode[''])) {
            $months[''] = null;
        }

        // Phases in board order, plus "Unscheduled" if anything costed sits there.
        $phases = [];
        foreach ($board->getMilestones() as $m) {
            $phases[$m->getId()] = $m;
        }
        if (isset($byPhase[0])) {
            $phases[0] = null;
        }

        return $this->render('admin/plan/budget.html.twig', [
            'board'     => $board,
            'allBoards' => $boardRepository->findBy([], ['createdAt' => 'ASC']),
            'byCode'    => $byCode,
            'byType'    => $byType,
            'codePhase' => $codePhase,
            'codeType'  => $codeType,
            'byPhase'   => $byPhase,
            'phases'    => $phases,
            'months'    => $months,
            'monthCode' => $monthCode,
            'lines'     => $lines,
            'onlyCode'  => $onlyCode,
            'onlyType'  => $onlyType,
            'total'     => $total,
        ]);
    }

    /**
     * Every cost line on the plan as a CSV for a spreadsheet: one row per line with its task's
     * details. Follows the Budget page's ?code= / ?type= filters, so with none it's everything.
     * Amounts are plain numbers (no £) so they add up; text that a spreadsheet would read as a
     * formula is prefixed with a quote.
     */
    #[Route('/{id}/budget.csv', name: 'app_admin_plan_budget_csv', requirements: ['id' => '\d+'])]
    public function budgetCsv(Request $request, Board $board, TaskRepository $taskRepository): Response
    {
        $onlyCode = $this->queryCostKey($request, 'code');
        $onlyType = $this->queryCostKey($request, 'type');

        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");   // BOM, so Excel reads it as UTF-8
        $cell = static fn (?string $v): string => $v !== null && preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : (string) $v;
        fputcsv($out, ['Task ID', 'Task', 'Status', 'Phase', 'Phase deadline', 'Stream', 'Tag', 'Assigned to', 'Start', 'Deadline', 'Month', 'Code', 'Type', 'For', 'Amount (GBP)'], escape: '');
        foreach ($taskRepository->findCostsForBoard($board) as $cost) {
            $code = $cost->getSource() ?? '';
            $type = $cost->getType() ?? '';
            if (($onlyCode !== null && $onlyCode !== $code) || ($onlyType !== null && $onlyType !== $type)) {
                continue;
            }
            $t = $cost->getTask();
            $m = $t->getMilestone();
            fputcsv($out, [
                $t->getId(),
                $cell($t->getTitle()),
                $t->getStatusLabel(),
                $cell($m?->getTitle() ?? 'Unscheduled'),
                $m?->getEndDate()?->format('Y-m-d') ?? '',
                $cell($t->getStream()?->getName()),
                $cell($t->getTag()?->getName()),
                $cell($t->getAssignee() ? ($t->getAssignee()->getDisplayName() ?: $t->getAssignee()->getEmail()) : null),
                $t->getStartDate()?->format('Y-m-d') ?? '',
                $t->getDueDate()?->format('Y-m-d') ?? '',
                self::costDate($cost)?->format('Y-m') ?? '',
                $cell($code),
                $cell($type),
                $cell($cost->getDescription()),
                $cost->getAmount(),
            ], escape: '');
        }
        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        $name = trim(preg_replace('/[^A-Za-z0-9]+/', '-', $board->getName()), '-') ?: 'plan';
        $suffix = ($onlyCode !== null ? '-' . ($onlyCode ?: 'no-code') : '') . ($onlyType !== null ? '-' . ($onlyType ?: 'no-type') : '');

        return new Response($csv, 200, [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => sprintf('attachment; filename="%s-costs%s-%s.csv"', strtolower($name), strtolower($suffix), date('Y-m-d')),
        ]);
    }

    /** When a cost falls due, for the by-month view: its task's deadline, else its phase's end date. */
    private static function costDate(TaskCost $cost): ?\DateTimeImmutable
    {
        return $cost->getTask()->getDueDate() ?? $cost->getTask()->getMilestone()?->getEndDate();
    }

    /** A Budget filter (?code= / ?type=): null when absent, '' for "none set" ('-'), else upper-case. */
    private function queryCostKey(Request $request, string $name): ?string
    {
        $value = $request->query->get($name);
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        return $value === '-' ? '' : strtoupper(trim($value));
    }

    /**
     * The same tasks as a timeline: a row per task, grouped by stream, with a bar from start to
     * deadline, each milestone's end date as a marker line, and arrows for dependencies (drawn
     * client-side). A task without a start date is drawn from the later of its milestone's start and
     * its dependencies' deadlines, hatched to show the start is estimated.
     */
    #[Route('/{id}/gantt', name: 'app_admin_plan_gantt', requirements: ['id' => '\d+'])]
    public function gantt(Request $request, Board $board, TaskRepository $taskRepository, BoardRepository $boardRepository): Response
    {
        [$tasks, $filters] = $this->filteredTasks($request, $board, $taskRepository);
        $filters['allBoards'] = $boardRepository->findBy([], ['createdAt' => 'ASC']);
        $today = new \DateTimeImmutable('today');

        // Milestones only have a deadline: each phase starts the day after the previous one's.
        $phaseStart = [];
        $previousEnd = null;
        foreach ($board->getMilestones() as $m) {
            $phaseStart[$m->getId()] = $previousEnd?->modify('+1 day');
            $previousEnd = $m->getEndDate() ?? $previousEnd;
        }

        // Work out each task's bar.
        $bars = [];
        foreach ($tasks as $task) {
            $end   = $task->getDueDate();
            $start = $task->getStartDate();
            $estimated = false;
            if (!$start) {
                $candidates = array_filter([$task->getMilestone() ? $phaseStart[$task->getMilestone()->getId()] ?? null : null]);
                foreach ($task->getDependsOn() as $dep) {
                    if ($dep->getDueDate()) {
                        $candidates[] = $dep->getDueDate()->modify('+1 day');
                    }
                }
                $start = $candidates ? max($candidates) : null;
                $estimated = $start !== null;
            }
            if ($end && (!$start || $start > $end)) {
                $start = $end;              // nothing better to go on: a one-day bar on the deadline
                $estimated = false;
            }
            if (!$end && $start) {
                $end = $start;              // no deadline: a one-day bar where it starts
            }
            $bars[$task->getId()] = ['task' => $task, 'start' => $start, 'end' => $end, 'estimated' => $estimated];
        }

        // The span: whole months around every bar and milestone.
        $dates = [];
        foreach ($bars as $bar) {
            array_push($dates, ...array_filter([$bar['start'], $bar['end']]));
        }
        foreach ($board->getMilestones() as $m) {
            array_push($dates, ...array_filter([$m->getEndDate()]));
        }
        if (!$dates) {
            $dates = [$today];
        }
        $rangeStart = min($dates)->modify('first day of this month');
        $rangeEnd   = max($dates)->modify('last day of this month');
        $days       = (int) $rangeStart->diff($rangeEnd)->days + 1;
        $offset     = static fn (\DateTimeImmutable $d) => (int) $rangeStart->diff($d)->format('%r%a');

        $months = [];
        for ($m = $rangeStart; $m <= $rangeEnd; $m = $m->modify('first day of next month')) {
            $months[] = ['label' => $m->format('M Y'), 'offset' => $offset($m), 'days' => (int) $m->format('t')];
        }

        $phases = [];
        foreach ($board->getMilestones() as $m) {
            if ($m->getEndDate()) {
                $phases[] = [
                    'milestone' => $m,
                    'start'     => isset($phaseStart[$m->getId()]) ? $offset($phaseStart[$m->getId()]) : null,
                    'end'       => $offset($m->getEndDate()) + 1,   // the line sits at the end of that day
                ];
            }
        }

        // Rows grouped by stream (board order, then "No stream"), each sorted by when it starts.
        $groups = [];
        foreach (array_merge($board->getStreams()->toArray(), [null]) as $stream) {
            $rows = array_filter($bars, static fn (array $b) => $b['task']->getStream() === $stream);
            if (!$rows) {
                continue;
            }
            usort($rows, static fn (array $a, array $b) =>
                [$a['start'] === null, $a['start'], $a['end'], $a['task']->getPosition()]
                <=> [$b['start'] === null, $b['start'], $b['end'], $b['task']->getPosition()]);
            $groups[] = ['stream' => $stream, 'rows' => array_map(static fn (array $b) => $b + [
                'offset' => $b['start'] ? $offset($b['start']) : null,
                'length' => $b['start'] ? $offset($b['end']) - $offset($b['start']) + 1 : null,
            ], $rows)];
        }

        // Mondays, for the week lines and labels shown when zoomed in to weeks.
        $weeks = [];
        for ($d = $rangeStart->modify('monday this week'); $d <= $rangeEnd; $d = $d->modify('+7 days')) {
            if ($d >= $rangeStart) {
                $weeks[] = ['offset' => $offset($d), 'label' => $d->format('j M')];
            }
        }

        return $this->render('admin/plan/gantt.html.twig', $filters + [
            'board'  => $board,
            'groups' => $groups,
            'months' => $months,
            'weeks'  => $weeks,
            'rangeStart' => $rangeStart,
            'phases' => $phases,
            'days'   => $days,
            'todayOffset' => $today >= $rangeStart && $today <= $rangeEnd ? $offset($today) : null,
            'today'  => $today,
        ]);
    }

    /**
     * The board's tasks with the view filters (tag, assignee, hide done) applied, plus the values
     * the shared header needs to show them.
     *
     * @return array{0: Task[], 1: array<string, mixed>}
     */
    private function filteredTasks(Request $request, Board $board, TaskRepository $taskRepository): array
    {
        $tagId      = $this->queryId($request, 'tag');
        $assigneeId = $this->queryId($request, 'assignee');
        $involvesId = $this->queryId($request, 'involves');
        $status     = $this->queryStatus($request);
        $search     = $this->querySearch($request);
        // Done tasks are hidden unless the box is unticked (which sends hideDone=0).
        $hideDone   = $request->query->has('hideDone') ? $request->query->getBoolean('hideDone') : true;
        if ($status === Task::STATUS_DONE) {
            $hideDone = false;   // asking for done tasks wins over hiding them
        }

        $allTasks = $taskRepository->findForBoard($board);

        // Each filter offers only the people who actually appear on this board.
        $assignees = $involved = [];
        foreach ($allTasks as $task) {
            if ($task->getAssignee()) {
                $assignees[$task->getAssignee()->getId()] = $task->getAssignee();
            }
            foreach ($task->getContacts() as $person) {
                $involved[$person->getId()] = $person;
            }
        }
        uasort($involved, static fn (User $a, User $b) => $a->getDisplayName() <=> $b->getDisplayName());

        $tasks = array_values(array_filter($allTasks, static function (Task $task) use ($tagId, $assigneeId, $involvesId, $status, $search, $hideDone) {
            if ($hideDone && $task->isDone()) {
                return false;
            }
            if ($status && $task->getStatus() !== $status) {
                return false;
            }
            if ($search !== '' && !self::matchesSearch($task, $search)) {
                return false;
            }
            if ($tagId && $task->getTag()?->getId() !== $tagId) {
                return false;
            }
            if ($assigneeId && $task->getAssignee()?->getId() !== $assigneeId) {
                return false;
            }
            if ($involvesId && !$task->getContacts()->exists(static fn ($k, User $u) => $u->getId() === $involvesId)) {
                return false;
            }
            return true;
        }));

        return [$tasks, [
            'assignees'       => $assignees,
            'currentTag'      => $tagId,
            'currentAssignee' => $assigneeId,
            'involvedPeople'  => $involved,
            'currentInvolves' => $involvesId,
            'currentStatus'   => $status,
            'currentSearch'   => $search,
            'hideDone'        => $hideDone,
        ]];
    }

    /**
     * Everything assigned to one team member (you, unless another is picked), across every plan,
     * grouped by plan, then by phase (milestone) in plan order, with what they finished in the last
     * fortnight at the bottom.
     */
    #[Route('/mine', name: 'app_admin_plan_mine')]
    public function mine(Request $request, TaskRepository $taskRepository, BoardRepository $boardRepository, UserRepository $userRepository): Response
    {
        /** @var User $me */
        $me   = $this->getUser();
        $team = $userRepository->findTeam('firstName');

        $person = $me;
        if ($forId = $this->queryId($request, 'for')) {
            foreach ($team as $member) {
                if ($member->getId() === $forId) {
                    $person = $member;
                }
            }
        }

        $today  = new \DateTimeImmutable('today');
        $phases = [];   // keyed by milestone id ("none-<board id>" / "none" for tasks without one)
        $done   = [];
        $includeInvolved = $request->query->getBoolean('involved');
        $status = $this->queryStatus($request);
        $search = $this->querySearch($request);
        foreach ($taskRepository->findAssignedTo($person, $includeInvolved) as $task) {
            if ($status && $task->getStatus() !== $status) {
                continue;
            }
            if ($search !== '' && !self::matchesSearch($task, $search)) {
                continue;
            }
            if ($task->isDone()) {
                if ($task->getCompletedAt() >= $today->modify('-14 days')) {
                    $done[] = $task;
                }
                continue;
            }
            $milestone = $task->getMilestone();
            $key = $milestone ? (string) $milestone->getId() : 'none-' . ($task->getBoard()?->getId() ?? 0);
            $phases[$key] ??= ['milestone' => $milestone, 'board' => $task->getBoard(), 'tasks' => [], 'overdue' => 0];
            $phases[$key]['tasks'][] = $task;   // already in deadline order
            if ($task->isOverdue($today)) {
                $phases[$key]['overdue']++;
            }
        }
        // Plan order: each board in turn (oldest first), its phases left to right, then its tasks with no phase.
        uasort($phases, static fn (array $a, array $b) => [
            $a['board']?->getId() ?? PHP_INT_MAX, $a['milestone'] === null, $a['milestone']?->getPosition(), $a['milestone']?->getId(),
        ] <=> [
            $b['board']?->getId() ?? PHP_INT_MAX, $b['milestone'] === null, $b['milestone']?->getPosition(), $b['milestone']?->getId(),
        ]);
        usort($done, static fn (Task $a, Task $b) => $b->getCompletedAt() <=> $a->getCompletedAt());

        // Then nest the phases under their plan, keeping that order ("No plan" last).
        $plans = [];
        foreach ($phases as $phase) {
            $key = $phase['board']?->getId() ?? 0;
            $plans[$key] ??= ['board' => $phase['board'], 'phases' => [], 'count' => 0, 'overdue' => 0];
            $plans[$key]['phases'][] = $phase;
            $plans[$key]['count']   += count($phase['tasks']);
            $plans[$key]['overdue'] += $phase['overdue'];
        }

        return $this->render('admin/plan/mine.html.twig', [
            'board'   => $boardRepository->findOneBy([], ['createdAt' => 'ASC']),
            'view'    => 'mine',
            'person'  => $person,
            'isMe'    => $person === $me,
            'includeInvolved' => $includeInvolved,
            'currentStatus'   => $status,
            'currentSearch'   => $search,
            'team'    => $team,
            'plans'   => $plans,
            'openCount' => array_sum(array_column($plans, 'count')),
            'done'    => $done,
            'today'   => $today,
        ]);
    }

    // ── Tasks ────────────────────────────────────────────────────────────────

    #[Route('/{id}/tasks/new', name: 'app_admin_plan_task_new', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function taskNew(Request $request, Board $board, TaskRepository $taskRepository, UserRepository $userRepository, EntityManagerInterface $em): Response
    {
        $task = (new Task(''))->setBoard($board);

        // Pre-fill from the cell's "+" link.
        $task->setMilestone($this->findIn($board->getMilestones()->toArray(), $this->queryId($request, 'milestone')));
        $task->setStream($this->findIn($board->getStreams()->toArray(), $this->queryId($request, 'stream')));
        $task->setTag($this->findIn($board->getTags()->toArray(), $this->queryId($request, 'tag')));

        // A card's "Copy": everything but the title and description comes from that task (?copy= on
        // the way in, then a hidden copyFrom field). It starts as To do, for whoever had the original.
        $copyId = $request->isMethod('POST') ? (int) $request->request->get('copyFrom', 0) : $this->queryId($request, 'copy');
        $source = $copyId ? $taskRepository->find($copyId) : null;
        if ($source && $source->getBoard() === $board) {
            $task->setMilestone($source->getMilestone())
                ->setStream($source->getStream())
                ->setTag($source->getTag())
                ->setStartDate($source->getStartDate())
                ->setDueDate($source->getDueDate());
            foreach ($source->getContacts() as $person) {
                $task->addContact($person);
            }
            // Its dependencies are pre-ticked by the form from $source (copyFrom) — not linked here,
            // which would touch the other tasks before anything's saved. On save the ticks decide.
        } else {
            $source = null;
        }

        $error = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('plan_task_new_' . $board->getId(), $request->request->get('_csrf_token'))) {
                $this->addFlash('error', 'Access denied.');
                return $this->redirectToRoute('app_admin_plan_board', ['id' => $board->getId()]);
            }

            $error = $this->applyTaskForm($request, $task, $board, $taskRepository, $userRepository);
            if (!$error) {
                /** @var User $user */
                $user = $this->getUser();
                $task->setCreatedBy($user);
                if ($source) {
                    $task->setAssignee($source->getAssignee());
                }
                $em->persist($task);
                $em->flush();

                $this->addFlash('success', $source ? sprintf('Task added, copied from "%s".', $source->getTitle()) : 'Task added.');
                return $this->taskSaved($request, $board, $task);
            }
        }

        return $this->renderTaskForm($task, $board, $error, $taskRepository, $userRepository, $source);
    }

    #[Route('/tasks/{id}/edit', name: 'app_admin_plan_task_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function taskEdit(Request $request, Task $task, TaskRepository $taskRepository, UserRepository $userRepository, EntityManagerInterface $em): Response
    {
        $board = $task->getBoard();
        if (!$board) {
            throw $this->createNotFoundException('This task isn\'t on a plan.');
        }

        $error = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('plan_task_edit_' . $task->getId(), $request->request->get('_csrf_token'))) {
                $this->addFlash('error', 'Access denied.');
                return $this->redirectToRoute('app_admin_plan_board', ['id' => $board->getId()]);
            }

            $error = $this->applyTaskForm($request, $task, $board, $taskRepository, $userRepository);
            if (!$error) {
                $em->flush();
                $this->addFlash('success', 'Task saved.');
                return $this->taskSaved($request, $board, $task);
            }
        }

        return $this->renderTaskForm($task, $board, $error, $taskRepository, $userRepository);
    }

    /**
     * Drag and drop on the board: moves a task to another milestone and/or stream (0 for none).
     * Only those two change — dates, tag, assignee and the rest stay as they are.
     */
    #[Route('/tasks/{id}/move', name: 'app_admin_plan_task_move', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function taskMove(Request $request, Task $task, EntityManagerInterface $em): JsonResponse
    {
        $board = $task->getBoard();
        if (!$board || !$this->isCsrfTokenValid('plan_task_move_' . $board->getId(), $request->request->get('_csrf_token'))) {
            return $this->json(['error' => 'Access denied.'], 403);
        }

        $milestoneId = (int) $request->request->get('milestone', 0);
        $streamId    = (int) $request->request->get('stream', 0);
        $milestone   = $this->findIn($board->getMilestones()->toArray(), $milestoneId);
        $stream      = $this->findIn($board->getStreams()->toArray(), $streamId);
        if (($milestoneId && !$milestone) || ($streamId && !$stream)) {
            return $this->json(['error' => 'That column or row isn\'t on this plan.'], 422);
        }

        if ($task->getMilestone() === $milestone && $task->getStream() === $stream) {
            return $this->json(['moved' => false]);
        }

        $task->setMilestone($milestone)->setStream($stream);
        $em->flush();

        $this->addFlash('success', sprintf('Moved "%s" to %s · %s.', $task->getTitle(),
            $milestone?->getTitle() ?? 'Unscheduled', $stream?->getName() ?? 'No stream'));

        return $this->json(['moved' => true]);
    }

    /**
     * Dragging a bar on the Gantt: sets the task's start date and deadline (either may be blank).
     * Only the dates change. Uses the same per-board token as the board's drag and drop. Answers
     * with JSON only — the Gantt updates the bar where it is rather than reloading.
     */
    #[Route('/tasks/{id}/dates', name: 'app_admin_plan_task_dates', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function taskDates(Request $request, Task $task, EntityManagerInterface $em): JsonResponse
    {
        $board = $task->getBoard();
        if (!$board || !$this->isCsrfTokenValid('plan_task_move_' . $board->getId(), $request->request->get('_csrf_token'))) {
            return $this->json(['error' => 'Access denied.'], 403);
        }

        $start = $this->parseDate($request->request->get('startDate', ''));
        $due   = $this->parseDate($request->request->get('dueDate', ''));
        if ($start === false || $due === false) {
            return $this->json(['error' => 'Those dates aren\'t valid.'], 422);
        }
        if ($start && $due && $start > $due) {
            return $this->json(['error' => 'The start would be after the deadline.'], 422);
        }

        $task->setStartDate($start)->setDueDate($due);
        $em->flush();

        // No flash: the Gantt updates the bar in place and confirms there, without reloading.
        return $this->json(['ok' => true, 'message' => sprintf('"%s": %s%s', $task->getTitle(),
            $start ? $start->format('j M') . ' – ' : '', $due ? 'due ' . $due->format('j M Y') : 'no deadline')]);
    }

    /** The card's "Mark done" / "Reopen" button. */
    #[Route('/tasks/{id}/status', name: 'app_admin_plan_task_status', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function taskStatus(Request $request, Task $task, EntityManagerInterface $em): Response
    {
        $board = $task->getBoard();
        if (!$this->isCsrfTokenValid('plan_task_status_' . $task->getId(), $request->request->get('_csrf_token')) || !$board) {
            $this->addFlash('error', 'Access denied.');
            return $board ? $this->redirectToRoute('app_admin_plan_board', ['id' => $board->getId()]) : $this->redirectToRoute('app_admin_plan');
        }

        $status = $request->request->get('status', '');
        if (!isset(Task::STATUSES[$status])) {
            $this->addFlash('error', 'Unknown status.');
            return $this->redirectToBoard($board, $task);
        }

        /** @var User $user */
        $user = $this->getUser();
        $task->setStatus($status, $user);
        $em->flush();

        if ($task->isDone() && ($open = $this->openDependencies($task))) {
            $this->addFlash('error', sprintf('Marked done, but it depends on %s, which %s still open.',
                $this->quotedList($open), count($open) === 1 ? 'is' : 'are'));
        } else {
            $this->addFlash('success', $task->isDone() ? 'Marked done.' : sprintf('"%s" is now %s.', $task->getTitle(), mb_strtolower($task->getStatusLabel())));
        }

        // The board's status menu posts in the background, then reloads the page itself.
        if ($request->isXmlHttpRequest()) {
            return $this->json(['status' => $task->getStatus(), 'label' => $task->getStatusLabel()]);
        }

        return $this->safeReturn($request) ?? $this->redirectToBoard($board, $task);
    }

    /**
     * A task's own page, the one task emails link to: its updates (discussion notes) newest first
     * on the left, with a box to add one, and everything about the task on the right. Status,
     * assignee and the edit form work as they do on the board, and come back here.
     */
    #[Route('/tasks/{id}', name: 'app_admin_plan_task', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function taskShow(Task $task, TaskDiscussion $discussion, TaskFileRepository $taskFileRepository): Response
    {
        $notes = array_reverse($this->noteRepository->findForTask($task->getId()));

        return $this->render('admin/plan/task.html.twig', [
            'task'        => $task,
            'board'       => $task->getBoard(),
            'notes'       => $notes,
            'filesByNote' => $taskFileRepository->findForNotes(array_map(static fn (Note $n) => $n->getId(), $notes)),
            'involved'    => $discussion->involved($task),
            'maxBytes'    => TaskFileUploader::MAX_UPLOAD_BYTES,
            'today'       => new \DateTimeImmutable('today'),
        ]);
    }

    /**
     * A task's discussion (see TaskDiscussion): its notes, oldest first, and a form to add one,
     * optionally emailing it to everyone involved. Files can come with a note (files[]): they're
     * stored on the task (TaskFileUploader), shown with the note, and every task email links to all
     * of the task's files. A note with only files says what was attached. The board opens this in
     * the task modal (XHR gets just the discussion, and a post answers with it again, refreshed); a
     * direct visit gets the full page.
     */
    #[Route('/tasks/{id}/discussion', name: 'app_admin_plan_task_discussion', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function taskDiscussion(Request $request, Task $task, TaskDiscussion $discussion, TaskFileUploader $uploader): Response
    {
        if (!$task->getBoard()) {
            throw $this->createNotFoundException('This task isn\'t on a plan.');
        }
        /** @var User $user */
        $user = $this->getUser();

        $errors = [];
        $message = null;
        $changed = false;
        if ($request->isMethod('POST')) {
            $content = trim((string) $request->request->get('content', ''));
            $uploads = array_values(array_filter($request->files->all('files')));
            if ($request->request->count() === 0 && $request->files->count() === 0 && (int) $request->server->get('CONTENT_LENGTH') > 0) {
                // Over post_max_size, PHP drops the whole post, token and all.
                $errors[] = 'Those files are too large together. Attach up to 15MB at a time.';
            } elseif (!$this->isCsrfTokenValid('plan_task_discussion_' . $task->getId(), $request->request->get('_csrf_token'))) {
                $errors[] = 'Your session has expired. Reload the page and try again.';
            } elseif ($content === '' && !$uploads) {
                $errors[] = 'Write a note or attach a file first.';
            } else {
                $files = [];
                foreach ($uploads as $upload) {
                    $result = $uploader->upload($task, $upload, $user);
                    if ($result instanceof TaskFile) {
                        $files[] = $result;
                    } else {
                        $errors[] = $result;
                    }
                }

                if ($content === '' && !$files) {
                    // Only files were sent and none of them made it: nothing to add.
                } else {
                    if ($content === '') {
                        $content = 'Attached ' . implode(', ', array_map(static fn (TaskFile $f) => $f->getOriginalFilename(), $files)) . '.';
                    }
                    $email  = $request->request->getBoolean('email');
                    $result = $discussion->add($task, $user, $content, $request->request->all('mentions'), $email, null, $files);
                    $changed = true;
                    $names = static fn (array $users) => implode(', ', array_map(static fn (User $u) => $u->getDisplayName() ?: $u->getEmail(), $users));
                    $message = $files ? sprintf('Note added with %d file%s.', count($files), count($files) === 1 ? '' : 's') : 'Note added.';
                    if ($result['added']) {
                        $message .= ' ' . $names($result['added']) . (count($result['added']) === 1 ? ' is' : ' are') . ' now involved.';
                    }
                    if ($email) {
                        // The author gets a copy too; say who else it went to.
                        $others = array_values(array_filter($result['emailed'], static fn (User $u) => $u !== $user));
                        $self   = count($others) < count($result['emailed']);
                        $message .= match (true) {
                            $others && $self => ' Emailed to ' . $names($others) . ', with a copy to you.',
                            (bool) $others   => ' Emailed to ' . $names($others) . '.',
                            $self            => ' Nobody else is involved yet, so it was only emailed to you.',
                            default          => ' Nobody is involved who can be emailed, so no email went out.',
                        };
                    }
                    if ($result['failed']) {
                        $errors[] = 'The email to ' . $names($result['failed']) . ' couldn\'t be sent. The note is saved.';
                    }
                }
            }

            // From the task page (back=task): straight back there, with how it went.
            $toTask = $request->request->get('back') === 'task';
            if (!$request->isXmlHttpRequest() && ($changed || !$errors || $toTask)) {
                if ($message) {
                    $this->addFlash('success', $message);
                }
                foreach ($errors as $error) {
                    $this->addFlash('error', $error);
                }
                return $this->redirectToRoute($toTask ? 'app_admin_plan_task' : 'app_admin_plan_task_discussion', ['id' => $task->getId()]);
            }
        }

        return $this->renderDiscussion($request, $task, $discussion, $errors, $message, $changed,
            $errors && !$changed ? (string) $request->request->get('content', '') : '');
    }

    /** Opens (images, PDFs) or downloads one of a task's files, for anyone signed in to admin: the links in task emails come here. */
    #[Route('/tasks/{id}/files/{fileId}', name: 'app_admin_plan_task_file', requirements: ['id' => '\d+', 'fileId' => '\d+'], methods: ['GET'])]
    public function taskFileDownload(Task $task, int $fileId, TaskFileRepository $taskFileRepository, TaskFileUploader $uploader): Response
    {
        $file = $taskFileRepository->find($fileId);
        if (!$file || $file->getTask() !== $task) {
            throw $this->createNotFoundException('That file isn\'t on this task any more.');
        }

        return $this->redirect($uploader->getDownloadUrl($file));
    }

    /** Removes a file from a task: whoever uploaded it, or an owner. The note it came with stays. */
    #[Route('/tasks/{id}/files/{fileId}/delete', name: 'app_admin_plan_task_file_delete', requirements: ['id' => '\d+', 'fileId' => '\d+'], methods: ['POST'])]
    public function taskFileDelete(Request $request, Task $task, int $fileId, TaskFileRepository $taskFileRepository, TaskFileUploader $uploader, TaskDiscussion $discussion, EntityManagerInterface $em): Response
    {
        $file = $taskFileRepository->find($fileId);
        $errors = [];
        $message = null;
        if (!$file || $file->getTask() !== $task) {
            $errors[] = 'That file isn\'t on this task any more.';
        } elseif (!$this->isCsrfTokenValid('plan_task_file_delete_' . $file->getId(), $request->request->get('_csrf_token'))) {
            $errors[] = 'Your session has expired. Reload the page and try again.';
        } elseif ($file->getUploadedBy() !== $this->getUser() && !$this->isGranted('ROLE_OWNER')) {
            $errors[] = 'Only whoever uploaded a file can remove it.';
        } else {
            $message = $file->getOriginalFilename() . ' removed.';
            $uploader->remove($file);
            $task->getFiles()->removeElement($file);
            $em->remove($file);
            $em->flush();
        }

        if (!$request->isXmlHttpRequest()) {
            if ($message) {
                $this->addFlash('success', $message);
            }
            foreach ($errors as $error) {
                $this->addFlash('error', $error);
            }
            return $this->redirectToRoute($request->request->get('back') === 'task' ? 'app_admin_plan_task' : 'app_admin_plan_task_discussion', ['id' => $task->getId()]);
        }

        return $this->renderDiscussion($request, $task, $discussion, $errors, $message, $message !== null);
    }

    /** @param string[] $errors */
    private function renderDiscussion(Request $request, Task $task, TaskDiscussion $discussion, array $errors, ?string $message, bool $changed, string $draft = ''): Response
    {
        $files = $task->getFiles()->toArray();
        $filesByNote = [];
        foreach ($files as $file) {
            if ($file->getNote()) {
                $filesByNote[$file->getNote()->getId()][] = $file;
            }
        }

        return $this->render($request->isXmlHttpRequest() ? 'admin/plan/_task_discussion.html.twig' : 'admin/plan/task_discussion.html.twig', [
            'board'       => $task->getBoard(),
            'task'        => $task,
            'notes'       => $this->noteRepository->findForTask($task->getId()),
            'involved'    => $discussion->involved($task),
            'files'       => $files,
            'filesByNote' => $filesByNote,
            'maxBytes'    => TaskFileUploader::MAX_UPLOAD_BYTES,
            'errors'      => $errors,
            'message'     => $message,
            'changed'     => $changed,
            'draft'       => $draft,
        ]);
    }

    /**
     * Ticks or unticks one to-do line in a task's description, from the board card's checklist
     * (XHR, JSON back). index is the item's position among the checklist lines, text what it said
     * when shown; if the description has changed since, nothing is saved and it answers 409 so the
     * card can ask for a reload.
     */
    #[Route('/tasks/{id}/checklist', name: 'app_admin_plan_task_checklist', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function taskChecklist(Request $request, Task $task, EntityManagerInterface $em): JsonResponse
    {
        if (!$this->isCsrfTokenValid('plan_task_checklist_' . $task->getId(), $request->request->get('_csrf_token'))) {
            return $this->json(['error' => 'Access denied.'], 403);
        }

        $index = $request->request->get('index');
        if (!is_numeric($index) || (int) $index < 0) {
            return $this->json(['error' => 'Unknown checklist item.'], 400);
        }

        $done = $request->request->getBoolean('done');
        if (!$task->setChecklistItem((int) $index, (string) $request->request->get('text', ''), $done)) {
            return $this->json(['error' => 'This checklist has changed since the page loaded. Reload to see the latest.'], 409);
        }
        $em->flush();

        return $this->json(['checked' => $done] + ($task->getChecklistProgress() ?? ['done' => 0, 'total' => 0]));
    }

    /**
     * The shared "Assign" modal (admin/_assign_modal.html.twig) posts the chosen team member here,
     * or nothing to unassign. Goes back to the page it came from (?returnTo=, kept within the plan).
     */
    #[Route('/tasks/{id}/assign', name: 'app_admin_plan_task_assign', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function taskAssign(Request $request, Task $task, UserRepository $userRepository, EntityManagerInterface $em): Response
    {
        $board = $task->getBoard();
        $back  = $this->safeReturn($request) ?? ($board ? $this->redirectToBoard($board, $task) : $this->redirectToRoute('app_admin_plan_mine'));

        if (!$this->isCsrfTokenValid('plan_task_assign_' . $task->getId(), $request->request->get('_csrf_token'))) {
            $this->addFlash('error', 'Access denied.');
            return $back;
        }

        $userId = (int) $request->request->get('userId', 0);
        if (!$userId) {
            $task->setAssignee(null);
            $em->flush();
            $this->addFlash('success', sprintf('"%s" is now unassigned.', $task->getTitle()));
            return $back;
        }

        $assignee = $userRepository->find($userId);
        if (!$assignee || !$assignee->isStaff()) {
            $this->addFlash('error', 'Tasks can only be assigned to a team member.');
            return $back;
        }

        $task->setAssignee($assignee);
        $em->flush();
        $this->addFlash('success', sprintf('"%s" assigned to %s.', $task->getTitle(), $assignee->getDisplayName() ?: $assignee->getEmail()));
        return $back;
    }

    #[Route('/tasks/{id}/delete', name: 'app_admin_plan_task_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function taskDelete(Request $request, Task $task, EntityManagerInterface $em, TaskFileUploader $uploader): Response
    {
        $board = $task->getBoard();
        if (!$this->isCsrfTokenValid('plan_task_delete_' . $task->getId(), $request->request->get('_csrf_token'))) {
            $this->addFlash('error', 'Access denied.');
            return $this->redirectToRoute('app_admin_plan_task_edit', ['id' => $task->getId()]);
        }

        // Its files' rows go with it (cascade), but the stored files need removing from S3.
        foreach ($task->getFiles() as $file) {
            $uploader->remove($file);
        }
        // Its discussion goes with it (notes point at their record by id, not a foreign key).
        $em->createQuery('DELETE FROM ' . Note::class . ' n WHERE n.noteableType = :type AND n.noteableId = :id')
            ->setParameters(['type' => Note::TYPE_TASK, 'id' => $task->getId()])
            ->execute();
        $em->remove($task);
        $em->flush();

        $this->addFlash('success', 'Task deleted.');
        return $board ? $this->redirectToRoute('app_admin_plan_board', ['id' => $board->getId()]) : $this->redirectToRoute('app_admin_plan');
    }

    // ── Milestones ───────────────────────────────────────────────────────────

    #[Route('/{id}/milestones/new', name: 'app_admin_plan_milestone_new', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function milestoneNew(Request $request, Board $board, EntityManagerInterface $em): Response
    {
        $error = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('plan_milestone_new_' . $board->getId(), $request->request->get('_csrf_token'))) {
                $this->addFlash('error', 'Access denied.');
                return $this->redirectToRoute('app_admin_plan_board', ['id' => $board->getId()]);
            }

            $values = $this->parseMilestoneForm($request, $error);
            if (!$error) {
                $last = $board->getMilestones()->last();
                $milestone = (new Milestone($board, $values['title']))->setPosition($last ? $last->getPosition() + 1 : 0);
                $this->applyMilestoneValues($milestone, $values);
                $em->persist($milestone);
                $em->flush();

                $this->addFlash('success', 'Milestone added.');
                return $this->redirectToRoute('app_admin_plan_board', ['id' => $board->getId()]);
            }
        }

        return $this->render('admin/plan/milestone_form.html.twig', [
            'board' => $board, 'milestone' => null, 'error' => $error,
        ]);
    }

    #[Route('/milestones/{id}/edit', name: 'app_admin_plan_milestone_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function milestoneEdit(Request $request, Milestone $milestone, EntityManagerInterface $em): Response
    {
        $board = $milestone->getBoard();
        $error = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('plan_milestone_edit_' . $milestone->getId(), $request->request->get('_csrf_token'))) {
                $this->addFlash('error', 'Access denied.');
                return $this->redirectToRoute('app_admin_plan_board', ['id' => $board->getId()]);
            }

            $values = $this->parseMilestoneForm($request, $error);
            if (!$error) {
                $this->applyMilestoneValues($milestone, $values);
                $em->flush();

                $this->addFlash('success', 'Milestone saved.');
                return $this->redirectToRoute('app_admin_plan_board', ['id' => $board->getId()]);
            }
        }

        return $this->render('admin/plan/milestone_form.html.twig', [
            'board' => $board, 'milestone' => $milestone, 'error' => $error,
        ]);
    }

    /** The ← / → arrows on a column header: swaps it with its neighbour. */
    #[Route('/milestones/{id}/move', name: 'app_admin_plan_milestone_move', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function milestoneMove(Request $request, Milestone $milestone, EntityManagerInterface $em): Response
    {
        $board = $milestone->getBoard();
        if (!$this->isCsrfTokenValid('plan_milestone_move_' . $milestone->getId(), $request->request->get('_csrf_token'))) {
            $this->addFlash('error', 'Access denied.');
            return $this->redirectToRoute('app_admin_plan_board', ['id' => $board->getId()]);
        }

        // Renumber first, so positions are distinct even if they weren't before.
        $ordered = array_values($board->getMilestones()->toArray());
        usort($ordered, static fn (Milestone $a, Milestone $b) => [$a->getPosition(), $a->getId()] <=> [$b->getPosition(), $b->getId()]);
        $index  = array_search($milestone, $ordered, true);
        $target = $index + ($request->request->get('direction') === 'left' ? -1 : 1);
        if ($index !== false && isset($ordered[$target])) {
            [$ordered[$index], $ordered[$target]] = [$ordered[$target], $ordered[$index]];
        }
        foreach ($ordered as $i => $m) {
            $m->setPosition($i);
        }
        $em->flush();

        return $this->redirectToRoute('app_admin_plan_board', ['id' => $board->getId()]);
    }

    #[Route('/milestones/{id}/delete', name: 'app_admin_plan_milestone_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function milestoneDelete(Request $request, Milestone $milestone, EntityManagerInterface $em): Response
    {
        $board = $milestone->getBoard();
        if (!$this->isCsrfTokenValid('plan_milestone_delete_' . $milestone->getId(), $request->request->get('_csrf_token'))) {
            $this->addFlash('error', 'Access denied.');
            return $this->redirectToRoute('app_admin_plan_milestone_edit', ['id' => $milestone->getId()]);
        }

        // Its tasks aren't deleted — the database sets their milestone to null, so they move to "Unscheduled".
        $board->getMilestones()->removeElement($milestone);
        $em->remove($milestone);
        $em->flush();

        $this->addFlash('success', 'Milestone deleted. Its tasks are now under "Unscheduled".');
        return $this->redirectToRoute('app_admin_plan_board', ['id' => $board->getId()]);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /**
     * Validates the task form and, only if it's all valid, applies it to $task. Returns an error
     * message (nothing applied) or null.
     */
    private function applyTaskForm(Request $request, Task $task, Board $board, TaskRepository $taskRepository, UserRepository $userRepository): ?string
    {
        $r = $request->request;

        $title = trim($r->get('title', ''));
        if ($title === '') {
            return 'Give the task a title.';
        }

        $milestone = $this->findIn($board->getMilestones()->toArray(), (int) $r->get('milestone'));
        $stream    = $this->findIn($board->getStreams()->toArray(), (int) $r->get('stream'));
        $tag       = $this->findIn($board->getTags()->toArray(), (int) $r->get('tag'));

        $start = $this->parseDate($r->get('startDate', ''));
        $due   = $this->parseDate($r->get('dueDate', ''));
        if ($start === false || $due === false) {
            return 'Enter dates as day, month and year.';
        }
        if ($start && $due && $start > $due) {
            return 'The start date is after the deadline.';
        }

        $boardTasks = [];
        foreach ($taskRepository->findBy(['board' => $board]) as $other) {
            $boardTasks[$other->getId()] = $other;
        }
        $dependsOn = [];
        foreach ((array) $r->all('dependsOn') as $id) {
            $other = $boardTasks[(int) $id] ?? null;
            if (!$other || $other === $task) {
                continue;
            }
            if ($task->getId() && $other->dependsOnTransitively($task)) {
                return sprintf('"%s" already waits on this task, so this task can\'t also wait on it.', $other->getTitle());
            }
            $dependsOn[] = $other;
        }

        // Linked people are team members only.
        $team = [];
        foreach ($userRepository->findTeam() as $member) {
            $team[$member->getId()] = $member;
        }
        $contacts = [];
        foreach ((array) $r->all('contacts') as $id) {
            if (!isset($team[(int) $id])) {
                return 'Only team members can be linked to a task.';
            }
            $contacts[] = $team[(int) $id];
        }

        // Cost lines: each needs an amount in pounds; a row left wholly blank is skipped.
        $costs = [];
        $costRows = $this->postedCostRows($request);
        foreach ($costRows as $i => $row) {
            if ($row['amount'] === '' && $row['description'] === '' && $row['source'] === '' && $row['type'] === '') {
                continue;
            }
            $amount = $this->parseAmount($row['amount']);
            if ($amount === null) {
                return sprintf('Cost line %d needs an amount in pounds, like 250 or 1,250.50.', $i + 1);
            }
            if (mb_strlen($row['source']) > 20) {
                return sprintf('Cost line %d: keep the code short, like "NL".', $i + 1);
            }
            if (mb_strlen($row['type']) > 20) {
                return sprintf('Cost line %d: keep the type short, like "EQUIP".', $i + 1);
            }
            $costs[] = $row + ['parsed' => $amount];
        }

        // A new task saved without a deadline takes its milestone's (unless it starts after that).
        $defaultedDue = false;
        if (!$task->getId() && !$due && $milestone?->getEndDate() && (!$start || $start <= $milestone->getEndDate())) {
            $due = $milestone->getEndDate();
            $defaultedDue = true;
        }

        // Newly linked dependencies due after this task's deadline would leave it unable to finish on
        // time (the board's red "fault"), so the deadline slips to the latest of them. Links that were
        // already there are left alone — this happens only when linking.
        $slippedTo = null;
        if ($due) {
            foreach ($dependsOn as $other) {
                $isNew = !$task->getDependsOn()->contains($other);
                if ($isNew && $other->getDueDate() && $other->getDueDate() > $due && (!$slippedTo || $other->getDueDate() > $slippedTo->getDueDate())) {
                    $slippedTo = $other;
                }
            }
            if ($slippedTo) {
                $this->addFlash('success', sprintf('Deadline moved from %s to %s to match "%s", which it now depends on.',
                    $due->format('j M Y'), $slippedTo->getDueDate()->format('j M Y'), $slippedTo->getTitle()));
                $due = $slippedTo->getDueDate();
            }
        }

        if ($defaultedDue && !$slippedTo) {
            $this->addFlash('success', sprintf('No deadline given, so it\'s due %s, the end of %s.', $due->format('j M Y'), $milestone->getTitle()));
        }

        // All valid — apply. Status and assignee aren't on this form: they're changed with the
        // status menu and the Assign modal (taskStatus(), taskAssign()), so a new task starts as
        // "To do" for nobody and an edit leaves both as they are.
        $task->setTitle($title)
            ->setDescription(trim(str_replace("\r\n", "\n", $r->get('description', ''))) ?: null)
            ->setMilestone($milestone)
            ->setStream($stream)
            ->setTag($tag)
            ->setStartDate($start)
            ->setDueDate($due);

        foreach ($task->getDependsOn()->toArray() as $existing) {
            if (!in_array($existing, $dependsOn, true)) {
                $task->removeDependency($existing);
            }
        }
        foreach ($dependsOn as $other) {
            $task->addDependency($other);
        }

        foreach ($task->getContacts()->toArray() as $existing) {
            if (!in_array($existing, $contacts, true)) {
                $task->removeContact($existing);
            }
        }
        foreach ($contacts as $user) {
            $task->addContact($user);
        }

        // Existing lines (by id) are updated in place; ones no longer posted are removed.
        $existingCosts = [];
        foreach ($task->getCosts() as $cost) {
            $existingCosts[$cost->getId()] = $cost;
        }
        $kept = [];
        foreach ($costs as $position => $row) {
            $cost = $row['id'] ? ($existingCosts[$row['id']] ?? null) : null;
            if (!$cost) {
                $cost = new TaskCost($task, $row['parsed']);
                $task->addCost($cost);
            }
            $cost->setAmount($row['parsed'])
                ->setDescription(mb_substr($row['description'], 0, 255) ?: null)
                ->setSource($row['source'])
                ->setType($row['type'])
                ->setPosition($position);
            $kept[] = $cost;
        }
        foreach ($task->getCosts()->toArray() as $cost) {
            if (!in_array($cost, $kept, true)) {
                $task->removeCost($cost);
            }
        }

        return null;
    }

    /**
     * The task form's cost rows as posted (costs[n][id|description|source|type|amount]), trimmed.
     *
     * @return list<array{id: int, description: string, source: string, type: string, amount: string}>
     */
    private function postedCostRows(Request $request): array
    {
        $rows = [];
        foreach ((array) $request->request->all('costs') as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rows[] = [
                'id'          => (int) ($row['id'] ?? 0),
                'description' => trim((string) ($row['description'] ?? '')),
                'source'      => strtoupper(trim((string) ($row['source'] ?? ''))),
                'type'        => strtoupper(trim((string) ($row['type'] ?? ''))),
                'amount'      => trim((string) ($row['amount'] ?? '')),
            ];
        }
        return $rows;
    }

    /** "£1,250.5" → "1250.50"; null unless it's a non-negative amount with at most 2 decimals. */
    private function parseAmount(string $value): ?string
    {
        $value = str_replace([',', '£', ' '], '', $value);
        if (!preg_match('/^\d{1,8}(\.\d{1,2})?$/', $value)) {
            return null;
        }
        return number_format((float) $value, 2, '.', '');
    }

    private function renderTaskForm(Task $task, Board $board, ?string $error, TaskRepository $taskRepository, UserRepository $userRepository, ?Task $copyFrom = null): Response
    {
        // Tasks this one can't depend on: itself, and anything already waiting on it (that would loop).
        $excluded = [];
        if ($task->getId()) {
            $excluded[$task->getId()] = true;
            $stack = $task->getDependents()->toArray();
            while ($stack) {
                $t = array_pop($stack);
                if (!isset($excluded[$t->getId()])) {
                    $excluded[$t->getId()] = true;
                    array_push($stack, ...$t->getDependents()->toArray());
                }
            }
        }

        $candidates = array_filter(
            $taskRepository->findForBoard($board),
            static fn (Task $t) => !isset($excluded[$t->getId()]),
        );

        // After a failed submit the form shows what was submitted, not what's saved.
        $request  = $this->container->get('request_stack')->getCurrentRequest();
        $contactIds = $request?->isMethod('POST')
            ? array_map('intval', (array) $request->request->all('contacts'))
            : $task->getContacts()->map(static fn (User $u) => $u->getId())->toArray();

        // The board's modal asks for just the form; a direct visit gets the full page.
        $template = $request?->isXmlHttpRequest() ? 'admin/plan/_task_form.html.twig' : 'admin/plan/task_form.html.twig';

        return $this->render($template, [
            'board'      => $board,
            'task'       => $task,
            'error'      => $error,
            'candidates' => $candidates,
            'contactIds' => $contactIds,
            'copyFrom'   => $copyFrom,
            'costRows'   => $request?->isMethod('POST')
                ? $this->postedCostRows($request)
                : $task->getCosts()->map(static fn (TaskCost $c) => [
                    'id' => $c->getId(), 'description' => $c->getDescription() ?? '', 'source' => $c->getSource() ?? '', 'type' => $c->getType() ?? '', 'amount' => preg_replace('/\.00$/', '', $c->getAmount()),
                ])->getValues(),
            'costSources' => $taskRepository->findCostSources(),
            'costTypes'   => $taskRepository->findCostTypes(),
            'team'       => $userRepository->findTeam('firstName'),
            // Shown beside the modal's title, linking to the discussion.
            'noteCount'  => $task->getId() ? $this->noteRepository->countForNoteable(Note::TYPE_TASK, $task->getId()) : 0,
        ], new Response(status: $error ? 422 : 200));
    }

    /** @return array{title: string, description: ?string, end: ?\DateTimeImmutable|false, color: ?string} */
    private function parseMilestoneForm(Request $request, ?string &$error): array
    {
        $r = $request->request;
        $values = [
            'title'       => trim($r->get('title', '')),
            'description' => trim(str_replace("\r\n", "\n", $r->get('description', ''))) ?: null,
            'end'         => $this->parseDate($r->get('endDate', '')),
            'color'       => preg_match('/^#[0-9a-fA-F]{6}$/', $r->get('color', '')) ? strtolower($r->get('color')) : null,
        ];

        if ($values['title'] === '') {
            $error = 'Give the milestone a title.';
        } elseif ($values['end'] === false) {
            $error = 'Enter the deadline as day, month and year.';
        }

        return $values;
    }

    private function applyMilestoneValues(Milestone $milestone, array $values): void
    {
        $milestone->setTitle($values['title'])
            ->setDescription($values['description'])
            ->setEndDate($values['end'] ?: null)
            ->setColor($values['color']);
    }

    /**
     * An id from the query string, or 0. The filter selects send an empty value for "All"/"Anyone",
     * which InputBag::getInt() rejects with an exception rather than reading as 0.
     */
    private function queryId(Request $request, string $key): int
    {
        $value = $request->query->get($key, '');
        return is_string($value) && ctype_digit($value) ? (int) $value : 0;
    }

    /** The search box's text, trimmed; '' for none. */
    private function querySearch(Request $request): string
    {
        $q = $request->query->get('q', '');
        return is_string($q) ? mb_substr(trim($q), 0, 100) : '';
    }

    /** Whether $search appears anywhere in the task's title or description, ignoring case. */
    private static function matchesSearch(Task $task, string $search): bool
    {
        return mb_stripos($task->getTitle(), $search) !== false
            || mb_stripos($task->getDescription() ?? '', $search) !== false;
    }

    /** A task status from the query string, or '' for any. */
    private function queryStatus(Request $request): string
    {
        $status = $request->query->get('status', '');
        return is_string($status) && isset(Task::STATUSES[$status]) ? $status : '';
    }

    /** null for blank, false for unparseable. */
    private function parseDate(?string $value): \DateTimeImmutable|false|null
    {
        $value = trim($value ?? '');
        if ($value === '') {
            return null;
        }
        return \DateTimeImmutable::createFromFormat('!Y-m-d', $value) ?: false;
    }

    /**
     * @template T of object
     * @param T[] $items
     * @return T|null
     */
    private function findIn(array $items, int $id): ?object
    {
        foreach ($items as $item) {
            if ($item->getId() === $id) {
                return $item;
            }
        }
        return null;
    }

    /** @return Task[] */
    private function openDependencies(Task $task): array
    {
        return array_values(array_filter($task->getDependsOn()->toArray(), static fn (Task $t) => !$t->isDone()));
    }

    private function quotedList(array $tasks): string
    {
        return implode(', ', array_map(static fn (Task $t) => '"' . $t->getTitle() . '"', $tasks));
    }

    /** A returnTo (posted, or in the query string) pointing back into the plan pages — anything else is ignored. */
    private function safeReturn(Request $request): ?Response
    {
        $to = (string) ($request->request->get('returnTo') ?? $request->query->get('returnTo', ''));
        return str_starts_with($to, '/admin/plan') && !str_contains($to, '//') ? $this->redirect($to) : null;
    }

    /** After a save: the modal gets the URL to go to (it reloads the board), a full page gets a redirect. */
    private function taskSaved(Request $request, Board $board, Task $task): Response
    {
        if ($request->isXmlHttpRequest()) {
            return $this->json(['redirect' => $this->generateUrl('app_admin_plan_board', ['id' => $board->getId()]) . '#task-' . $task->getId()]);
        }
        return $this->redirectToBoard($board, $task);
    }

    private function redirectToBoard(Board $board, Task $task): Response
    {
        return $this->redirect($this->generateUrl('app_admin_plan_board', ['id' => $board->getId()]) . '#task-' . $task->getId());
    }
}
