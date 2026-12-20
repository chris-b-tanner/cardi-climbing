<?php

namespace App\Entity;

use App\Repository\TaskRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A piece of work with a deadline. On a Board it sits in a Milestone (column) and Stream (row);
 * without a board it's a standalone action. Tasks can depend on others: one is "blocked" until
 * everything it depends on is done (isBlocked()), and the dependencies draw the Gantt arrows.
 *
 * Tags are many-to-many so the model can grow into it, but the UI keeps to one per task for now.
 */
#[ORM\Entity(repositoryClass: TaskRepository::class)]
#[ORM\Index(name: 'idx_task_due', columns: ['due_date'])]
class Task
{
    public const STATUS_TODO        = 'todo';
    public const STATUS_IN_PROGRESS = 'in_progress';
    /** Stuck on something outside the plan (set by hand), as opposed to isBlocked(): waiting on another task. */
    public const STATUS_BLOCKED     = 'blocked';
    public const STATUS_DONE        = 'done';

    public const STATUSES = [
        self::STATUS_TODO        => 'To do',
        self::STATUS_IN_PROGRESS => 'In progress',
        self::STATUS_BLOCKED     => 'Blocked',
        self::STATUS_DONE        => 'Done',
    ];

    /**
     * A to-do line in a description: "[x]", "[ ]" or "[]", optionally after a list marker ("- ").
     * Group 1 is the mark ("x"/"X" when ticked), group 2 the item's text. Shared with the
     * |checklist Twig filter that draws them as checkboxes.
     */
    public const CHECKLIST_LINE = '/^\s*(?:[-*+]\s+)?\[([ xX]?)\]\s*(.*)$/u';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Board::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?Board $board = null;

    #[ORM\ManyToOne(targetEntity: Milestone::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Milestone $milestone = null;

    #[ORM\ManyToOne(targetEntity: Stream::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Stream $stream = null;

    /** @var Collection<int, TaskTag> */
    #[ORM\ManyToMany(targetEntity: TaskTag::class)]
    #[ORM\JoinTable(name: 'task_task_tag')]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(onDelete: 'CASCADE')]
    private Collection $tags;

    #[ORM\Column(length: 255)]
    private string $title;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $description = null;

    /** Optional — without it, the Gantt draws from the column's start or the latest dependency. */
    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $startDate = null;

    /** The deadline. */
    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $dueDate = null;

    #[ORM\Column(length: 20, options: ['default' => self::STATUS_TODO])]
    private string $status = self::STATUS_TODO;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $completedAt = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $completedBy = null;

    /** The team member doing it. */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $assignee = null;

    /** CRM people the task concerns — a solicitor, a funder's contact, a supplier. @var Collection<int, User> */
    #[ORM\ManyToMany(targetEntity: User::class)]
    #[ORM\JoinTable(name: 'task_contact')]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(onDelete: 'CASCADE')]
    private Collection $contacts;

    /** Tasks that must be done before this one. @var Collection<int, Task> */
    #[ORM\ManyToMany(targetEntity: Task::class, inversedBy: 'dependents')]
    #[ORM\JoinTable(name: 'task_dependency')]
    #[ORM\JoinColumn(name: 'task_id', onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(name: 'depends_on_id', onDelete: 'CASCADE')]
    private Collection $dependsOn;

    /** Tasks waiting on this one. @var Collection<int, Task> */
    #[ORM\ManyToMany(targetEntity: Task::class, mappedBy: 'dependsOn')]
    private Collection $dependents;

    /** @var Collection<int, TaskCost> */
    #[ORM\OneToMany(targetEntity: TaskCost::class, mappedBy: 'task', cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => 'ASC', 'id' => 'ASC'])]
    private Collection $costs;

    /** Documents and photos attached to the task, oldest first. @var Collection<int, TaskFile> */
    #[ORM\OneToMany(targetEntity: TaskFile::class, mappedBy: 'task')]
    #[ORM\OrderBy(['uploadedAt' => 'ASC', 'id' => 'ASC'])]
    private Collection $files;

    #[ORM\Column(options: ['default' => 0])]
    private int $position = 0;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $createdBy = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(string $title)
    {
        $this->title      = $title;
        $this->createdAt  = new \DateTimeImmutable();
        $this->tags       = new ArrayCollection();
        $this->contacts   = new ArrayCollection();
        $this->dependsOn  = new ArrayCollection();
        $this->dependents = new ArrayCollection();
        $this->costs      = new ArrayCollection();
        $this->files      = new ArrayCollection();
    }

    public function getId(): ?int { return $this->id; }

    public function getBoard(): ?Board { return $this->board; }
    public function setBoard(?Board $board): static { $this->board = $board; return $this; }

    public function getMilestone(): ?Milestone { return $this->milestone; }
    public function setMilestone(?Milestone $milestone): static { $this->milestone = $milestone; return $this; }

    public function getStream(): ?Stream { return $this->stream; }
    public function setStream(?Stream $stream): static { $this->stream = $stream; return $this; }

    /** @return Collection<int, TaskTag> */
    public function getTags(): Collection { return $this->tags; }

    /** The one tag the UI works with for now — the first, if there are several. */
    public function getTag(): ?TaskTag { return $this->tags->first() ?: null; }

    /** Replaces all tags with $tag (or none) — the single-tag rule the UI keeps to. */
    public function setTag(?TaskTag $tag): static
    {
        $this->tags->clear();
        if ($tag) {
            $this->tags->add($tag);
        }
        return $this;
    }

    public function getTitle(): string { return $this->title; }
    public function setTitle(string $title): static { $this->title = $title; return $this; }

    public function getDescription(): ?string { return $this->description; }

    /**
     * How many of the description's to-do lines are ticked, or null when it has none.
     *
     * @return array{done: int, total: int}|null
     */
    public function getChecklistProgress(): ?array
    {
        $done = $total = 0;
        foreach (preg_split('/\R/', (string) $this->description) as $line) {
            if (preg_match(self::CHECKLIST_LINE, $line, $m)) {
                $total++;
                $done += strtolower($m[1]) === 'x' ? 1 : 0;
            }
        }
        return $total ? ['done' => $done, 'total' => $total] : null;
    }

    /**
     * Ticks or unticks the description's $index-th to-do line (0-based), changing only its box.
     * $expectedText guards against the description having changed since it was shown: if that
     * line isn't there with that text, nothing changes and it returns false. Unticked boxes are
     * written the way this description already writes them ("[]" or "[ ]").
     */
    public function setChecklistItem(int $index, string $expectedText, bool $done): bool
    {
        $lines = preg_split('/\R/', (string) $this->description);
        $emptyBox = preg_match('/^\s*(?:[-*+]\s+)?\[\]/m', (string) $this->description) ? '[]' : '[ ]';
        $n = 0;
        foreach ($lines as $i => $line) {
            if (!preg_match(self::CHECKLIST_LINE, $line, $m)) {
                continue;
            }
            if ($n++ !== $index) {
                continue;
            }
            if (trim($m[2]) !== trim($expectedText)) {
                return false;
            }
            $lines[$i] = preg_replace('/^(\s*(?:[-*+]\s+)?)\[[ xX]?\]/u', '${1}' . ($done ? '[x]' : $emptyBox), $line, 1);
            $this->description = implode("\n", $lines);
            return true;
        }
        return false;
    }
    public function setDescription(?string $description): static { $this->description = $description; return $this; }

    public function getStartDate(): ?\DateTimeImmutable { return $this->startDate; }
    public function setStartDate(?\DateTimeImmutable $startDate): static { $this->startDate = $startDate; return $this; }

    public function getDueDate(): ?\DateTimeImmutable { return $this->dueDate; }
    public function setDueDate(?\DateTimeImmutable $dueDate): static { $this->dueDate = $dueDate; return $this; }

    public function getStatus(): string { return $this->status; }
    public function getStatusLabel(): string { return self::STATUSES[$this->status] ?? $this->status; }

    /** Setting done stamps who and when; moving off done clears it. */
    public function setStatus(string $status, ?User $by = null): static
    {
        if (!isset(self::STATUSES[$status])) {
            throw new \InvalidArgumentException("Unknown task status \"$status\".");
        }
        if ($status === self::STATUS_DONE && $this->status !== self::STATUS_DONE) {
            $this->completedAt = new \DateTimeImmutable();
            $this->completedBy = $by;
        } elseif ($status !== self::STATUS_DONE) {
            $this->completedAt = null;
            $this->completedBy = null;
        }
        $this->status = $status;
        return $this;
    }

    public function isDone(): bool { return $this->status === self::STATUS_DONE; }
    /** Marked Blocked (the status), whatever its dependencies. */
    public function isMarkedBlocked(): bool { return $this->status === self::STATUS_BLOCKED; }

    public function getCompletedAt(): ?\DateTimeImmutable { return $this->completedAt; }
    public function getCompletedBy(): ?User { return $this->completedBy; }

    /** Waiting on at least one unfinished task it depends on. */
    public function isBlocked(): bool
    {
        if ($this->isDone()) {
            return false;
        }
        foreach ($this->dependsOn as $task) {
            if (!$task->isDone()) {
                return true;
            }
        }
        return false;
    }

    /**
     * Unfinished tasks this one depends on whose deadline is after this task's — a fault in the plan,
     * since this task can't be done by its deadline if it's waiting on them. Done dependencies don't
     * count; nor does anything without a deadline.
     *
     * @return Task[]
     */
    public function getLateDependencies(): array
    {
        if ($this->dueDate === null || $this->isDone()) {
            return [];
        }
        return array_values(array_filter(
            $this->dependsOn->toArray(),
            fn (Task $dep) => !$dep->isDone() && $dep->getDueDate() !== null && $dep->getDueDate() > $this->dueDate,
        ));
    }

    public function hasDeadlineConflict(): bool
    {
        return $this->getLateDependencies() !== [];
    }

    public function isOverdue(?\DateTimeImmutable $today = null): bool
    {
        $today ??= new \DateTimeImmutable('today');
        return !$this->isDone() && $this->dueDate !== null && $this->dueDate < $today;
    }

    /** Due after its column's end date — it's spilling into the next phase. */
    public function isPastMilestone(): bool
    {
        $end = $this->milestone?->getEndDate();
        return $end !== null && $this->dueDate !== null && $this->dueDate > $end;
    }

    public function getAssignee(): ?User { return $this->assignee; }
    public function setAssignee(?User $assignee): static { $this->assignee = $assignee; return $this; }

    /** @return Collection<int, User> */
    /** @return Collection<int, TaskCost> */
    /** @return Collection<int, TaskFile> */
    public function getFiles(): Collection { return $this->files; }

    public function getCosts(): Collection { return $this->costs; }

    public function addCost(TaskCost $cost): static
    {
        if (!$this->costs->contains($cost)) {
            $this->costs->add($cost);
        }
        return $this;
    }

    public function removeCost(TaskCost $cost): static { $this->costs->removeElement($cost); return $this; }

    /** Sum of the cost lines in pounds, as a 2dp string. */
    public function getCostTotal(): string
    {
        $pence = 0;
        foreach ($this->costs as $cost) {
            $pence += (int) round((float) $cost->getAmount() * 100);
        }
        return number_format($pence / 100, 2, '.', '');
    }

    public function getContacts(): Collection { return $this->contacts; }

    public function addContact(User $user): static
    {
        if (!$this->contacts->contains($user)) {
            $this->contacts->add($user);
        }
        return $this;
    }

    public function removeContact(User $user): static { $this->contacts->removeElement($user); return $this; }

    /** @return Collection<int, Task> */
    public function getDependsOn(): Collection { return $this->dependsOn; }

    /** @return Collection<int, Task> */
    public function getDependents(): Collection { return $this->dependents; }

    /** Makes this task wait on $task. Refuses itself, and anything that would loop back round. */
    public function addDependency(Task $task): static
    {
        if ($task === $this || $task->dependsOnTransitively($this)) {
            throw new \InvalidArgumentException(sprintf('"%s" can\'t depend on "%s" — that would make a loop.', $this->title, $task->getTitle()));
        }
        if (!$this->dependsOn->contains($task)) {
            $this->dependsOn->add($task);
            $task->dependents->add($this);
        }
        return $this;
    }

    public function removeDependency(Task $task): static
    {
        $this->dependsOn->removeElement($task);
        $task->dependents->removeElement($this);
        return $this;
    }

    /** Whether $task is anywhere up this task's dependency chain. */
    public function dependsOnTransitively(Task $task): bool
    {
        $seen  = [];
        $stack = $this->dependsOn->toArray();
        while ($stack) {
            $current = array_pop($stack);
            if ($current === $task) {
                return true;
            }
            $key = spl_object_id($current);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            array_push($stack, ...$current->getDependsOn()->toArray());
        }
        return false;
    }

    public function getPosition(): int { return $this->position; }
    public function setPosition(int $position): static { $this->position = $position; return $this; }

    public function getCreatedBy(): ?User { return $this->createdBy; }
    public function setCreatedBy(?User $createdBy): static { $this->createdBy = $createdBy; return $this; }

    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
}
