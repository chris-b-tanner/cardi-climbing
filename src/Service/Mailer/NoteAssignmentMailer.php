<?php

namespace App\Service\Mailer;

use App\Entity\Note;
use App\Entity\User;
use App\Service\TaskDiscussion;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;

/** Notifies a team member by email the moment a pinned note is assigned to them — the same information shown on their card at /admin/actions, plus a direct link to the record the note is attached to. */
class NoteAssignmentMailer
{
    private const TYPE_SINGULAR = [
        Note::TYPE_MEMBER   => 'member',
        Note::TYPE_ATTENDEE => 'booking',
        Note::TYPE_EVENT    => 'event',
        Note::TYPE_PRODUCT  => 'product',
        Note::TYPE_ORDER    => 'sale',
        Note::TYPE_ASSET    => 'asset',
        Note::TYPE_PURCHASE_ORDER => 'purchase order',
        Note::TYPE_TASK => 'task',
    ];

    /** Capitalised noun used in the subject/title, e.g. "User action assigned to you" — distinct from TYPE_SINGULAR, which stays lowercase for the "View {type}" link. */
    private const TYPE_ENTITY_NAME = [
        Note::TYPE_MEMBER   => 'User',
        Note::TYPE_ATTENDEE => 'Booking',
        Note::TYPE_EVENT    => 'Event',
        Note::TYPE_PRODUCT  => 'Product',
        Note::TYPE_ORDER    => 'Sale',
        Note::TYPE_ASSET    => 'Asset',
        Note::TYPE_PURCHASE_ORDER => 'Purchase order',
        Note::TYPE_TASK => 'Task',
    ];

    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly TaskDiscussion $taskDiscussion,
        #[Autowire('%env(MAILER_FROM)%')]      private readonly string $mailerFrom,
        #[Autowire('%env(MAILER_FROM_NAME)%')] private readonly string $mailerFromName,
    ) {}

    /** @param array{label: string, url: ?string, company?: ?string, tags?: string[], person?: User} $target Resolved via NoteableResolver::resolve($note, absolute: true). */
    public function sendAssigned(Note $note, array $target, User $assignedBy): void
    {
        $assignee = $note->getAssignedTo();
        if (!$assignee || !$assignee->getEmail()) {
            return;
        }
        // A task note goes as the task's own email (blank template, files, reply ref).
        if ($this->taskDiscussion->notifyAbout($note, $assignee, $assignedBy->getDisplayName() . ' assigned this note to you.')) {
            return;
        }

        $entityName = self::TYPE_ENTITY_NAME[$note->getNoteableType()] ?? 'Record';

        $email = (new TemplatedEmail())
            ->from(new Address($this->mailerFrom, $this->mailerFromName))
            ->to($assignee->getEmail())
            ->subject($entityName . ' action assigned to you: ' . $target['label'])
            ->htmlTemplate('email/note_assigned.html.twig')
            ->textTemplate('email/note_assigned.txt.twig')
            ->context([
                'note'        => $note,
                'target'      => $target,
                'assignee'    => $assignee,
                'assignedBy'  => $assignedBy,
                'typeLabel'   => self::TYPE_SINGULAR[$note->getNoteableType()] ?? 'record',
                'entityName'  => $entityName,
            ]);

        $this->mailer->send($email);
    }
}
