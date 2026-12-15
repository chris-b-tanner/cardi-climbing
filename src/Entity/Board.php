<?php

namespace App\Entity;

use App\Repository\BoardRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A project plan: milestones as columns, streams as rows, tasks in the cells (see AdminPlanController).
 * Tasks don't need a board — a standalone task is just an action with a deadline.
 */
#[ORM\Entity(repositoryClass: BoardRepository::class)]
class Board
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 120)]
    private string $name;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $description = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** @var Collection<int, Milestone> */
    #[ORM\OneToMany(targetEntity: Milestone::class, mappedBy: 'board', cascade: ['persist'])]
    #[ORM\OrderBy(['position' => 'ASC'])]
    private Collection $milestones;

    /** @var Collection<int, Stream> */
    #[ORM\OneToMany(targetEntity: Stream::class, mappedBy: 'board', cascade: ['persist'])]
    #[ORM\OrderBy(['position' => 'ASC'])]
    private Collection $streams;

    /** @var Collection<int, TaskTag> */
    #[ORM\OneToMany(targetEntity: TaskTag::class, mappedBy: 'board', cascade: ['persist'])]
    #[ORM\OrderBy(['position' => 'ASC'])]
    private Collection $tags;

    public function __construct(string $name)
    {
        $this->name       = $name;
        $this->createdAt  = new \DateTimeImmutable();
        $this->milestones = new ArrayCollection();
        $this->streams    = new ArrayCollection();
        $this->tags       = new ArrayCollection();
    }

    public function getId(): ?int { return $this->id; }

    public function getName(): string { return $this->name; }
    public function setName(string $name): static { $this->name = $name; return $this; }

    public function getDescription(): ?string { return $this->description; }
    public function setDescription(?string $description): static { $this->description = $description; return $this; }

    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }

    /** @return Collection<int, Milestone> */
    public function getMilestones(): Collection { return $this->milestones; }

    /** @return Collection<int, Stream> */
    public function getStreams(): Collection { return $this->streams; }

    /** @return Collection<int, TaskTag> */
    public function getTags(): Collection { return $this->tags; }
}
