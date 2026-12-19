<?php

namespace App\Entity;

use App\Repository\TaskFileRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * A document or photo attached to a plan task: a quote, a drawing, a signed form. Stored privately in
 * S3 and downloaded through a short-lived presigned URL (TaskFileUploader), so a link only works for
 * someone signed in to admin. Usually added with a note in the task's discussion, which it then
 * remembers ($note) so the discussion can show it with that note. Every task email lists every
 * file on the task (TaskNoteMailer and the mention and assignment emails).
 */
#[ORM\Entity(repositoryClass: TaskFileRepository::class)]
class TaskFile
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Task::class, inversedBy: 'files')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Task $task;

    /** The discussion note it came with, if any. */
    #[ORM\ManyToOne(targetEntity: Note::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Note $note = null;

    /** S3 object key (not a URL). */
    #[ORM\Column(length: 255)]
    private string $s3Key;

    #[ORM\Column(length: 255)]
    private string $originalFilename;

    #[ORM\Column(length: 100)]
    private string $mimeType;

    #[ORM\Column]
    private int $sizeBytes;

    #[ORM\Column]
    private \DateTimeImmutable $uploadedAt;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $uploadedBy = null;

    public function __construct(Task $task, string $s3Key, string $originalFilename, string $mimeType, int $sizeBytes, ?User $uploadedBy)
    {
        $this->task             = $task;
        $this->s3Key            = $s3Key;
        $this->originalFilename = $originalFilename;
        $this->mimeType         = $mimeType;
        $this->sizeBytes        = $sizeBytes;
        $this->uploadedBy       = $uploadedBy;
        $this->uploadedAt       = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getTask(): Task { return $this->task; }
    public function getNote(): ?Note { return $this->note; }
    public function setNote(?Note $note): static { $this->note = $note; return $this; }
    public function getS3Key(): string { return $this->s3Key; }
    public function getOriginalFilename(): string { return $this->originalFilename; }
    public function getMimeType(): string { return $this->mimeType; }
    public function getSizeBytes(): int { return $this->sizeBytes; }
    public function getUploadedAt(): \DateTimeImmutable { return $this->uploadedAt; }
    public function getUploadedBy(): ?User { return $this->uploadedBy; }

    public function isImage(): bool
    {
        return str_starts_with($this->mimeType, 'image/');
    }

    /** A Bootstrap icon class for the kind of file. */
    public function getIcon(): string
    {
        return match (true) {
            $this->isImage()                                  => 'bi-file-earmark-image',
            $this->mimeType === 'application/pdf'             => 'bi-file-earmark-pdf',
            str_contains($this->mimeType, 'word')             => 'bi-file-earmark-word',
            str_contains($this->mimeType, 'sheet') || str_contains($this->mimeType, 'excel') || $this->mimeType === 'text/csv' => 'bi-file-earmark-spreadsheet',
            str_contains($this->mimeType, 'presentation') || str_contains($this->mimeType, 'powerpoint') => 'bi-file-earmark-slides',
            str_contains($this->mimeType, 'zip')              => 'bi-file-earmark-zip',
            default                                           => 'bi-file-earmark',
        };
    }

    public function getFormattedSize(): string
    {
        return $this->sizeBytes >= 1024 * 1024
            ? round($this->sizeBytes / (1024 * 1024), 1) . ' MB'
            : max(1, (int) round($this->sizeBytes / 1024)) . ' KB';
    }
}
