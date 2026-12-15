<?php

namespace App\Entity;

use App\Repository\TaskTagRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Who a task falls to, e.g. Director, Centre Manager, Volunteer, Specialist. Belongs to one Board.
 * Separate from the member Tag, which drives CRM segments and newsletter interests.
 */
#[ORM\Entity(repositoryClass: TaskTagRepository::class)]
class TaskTag
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Board::class, inversedBy: 'tags')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Board $board;

    #[ORM\Column(length: 60)]
    private string $name;

    /** Chip background as hex; the text colour is picked for contrast (getTextColor()). */
    #[ORM\Column(length: 7, nullable: true)]
    private ?string $color = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $position = 0;

    public function __construct(Board $board, string $name)
    {
        $this->board = $board;
        $this->name  = $name;
        $board->getTags()->add($this);
    }

    public function getId(): ?int { return $this->id; }
    public function getBoard(): Board { return $this->board; }

    public function getName(): string { return $this->name; }
    public function setName(string $name): static { $this->name = $name; return $this; }

    public function getColor(): ?string { return $this->color; }
    public function setColor(?string $color): static { $this->color = $color; return $this; }

    public function getEffectiveColor(): string { return $this->color ?? '#e5e7eb'; }

    /** Dark or white text, whichever reads better on the chip colour. */
    public function getTextColor(): string
    {
        $hex = ltrim($this->getEffectiveColor(), '#');
        [$r, $g, $b] = array_map('hexdec', str_split($hex, 2));
        return (0.299 * $r + 0.587 * $g + 0.114 * $b) > 150 ? '#1a1a1a' : '#ffffff';
    }

    public function getPosition(): int { return $this->position; }
    public function setPosition(int $position): static { $this->position = $position; return $this; }
}
