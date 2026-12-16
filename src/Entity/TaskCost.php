<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One cost line on a Task, in GBP: an amount, what it's for, a code (e.g. "NL", stored as $source)
 * naming where it might be funded from, and a type (e.g. "EQUIP") for what kind of spend it is, so
 * the budget can be grouped either way. A task can have several; they're edited with the task and
 * go when it does.
 */
#[ORM\Entity]
#[ORM\Index(name: 'idx_task_cost_source', columns: ['source'])]
#[ORM\Index(name: 'idx_task_cost_type', columns: ['cost_type'])]
class TaskCost
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'costs')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Task $task;

    /** Pounds, two decimal places (a string, as Doctrine returns decimals). */
    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 2)]
    private string $amount;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $description = null;

    /** Short upper-case funding source code, e.g. "NL"; null while it's not yet known. */
    #[ORM\Column(length: 20, nullable: true)]
    private ?string $source = null;

    /** Short upper-case cost type, e.g. "EQUIP"; set the same way as the code. Null while not known. */
    #[ORM\Column(name: 'cost_type', length: 20, nullable: true)]
    private ?string $type = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $position = 0;

    public function __construct(Task $task, string $amount)
    {
        $this->task   = $task;
        $this->amount = $amount;
    }

    public function getId(): ?int { return $this->id; }
    public function getTask(): Task { return $this->task; }

    public function getAmount(): string { return $this->amount; }
    public function setAmount(string $amount): static { $this->amount = $amount; return $this; }

    public function getDescription(): ?string { return $this->description; }
    public function setDescription(?string $description): static { $this->description = $description; return $this; }

    public function getSource(): ?string { return $this->source; }
    public function setSource(?string $source): static
    {
        $source = $source !== null ? strtoupper(trim($source)) : null;
        $this->source = $source !== '' ? $source : null;
        return $this;
    }

    public function getType(): ?string { return $this->type; }
    public function setType(?string $type): static
    {
        $type = $type !== null ? strtoupper(trim($type)) : null;
        $this->type = $type !== '' ? $type : null;
        return $this;
    }

    public function getPosition(): int { return $this->position; }
    public function setPosition(int $position): static { $this->position = $position; return $this; }
}
