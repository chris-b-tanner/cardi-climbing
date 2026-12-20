<?php

namespace App\Controller\Admin;

use App\Entity\Note;
use App\Entity\User;
use App\Message\SendScheduledNoteEmailMessage;
use App\Repository\AssetRepository;
use App\Repository\AttendeeRepository;
use App\Repository\EventRepository;
use App\Repository\NoteRepository;
use App\Repository\ProductRepository;
use App\Repository\PurchaseOrderRepository;
use App\Repository\SalesOrderRepository;
use App\Repository\TaskRepository;
use App\Repository\UserRepository;
use App\Service\Mailer\ContactNoteMailer;
use App\Service\Mailer\ContactQuickEmailMailer;
use App\Service\Mailer\ContactWatchMailer;
use App\Service\Mailer\EmailOpenTracking;
use App\Service\NoteableResolver;
use App\Service\Mailer\NoteAssignmentMailer;
use App\Service\Mailer\NoteMentionMailer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Generic add/pin/delete for Notes attached to any of the seven noteable types — shared by the
 * Member, Attendee, Event, Product, Order, Asset, and Purchase order admin pages rather than one set of actions per type.
 */
#[Route('/admin/notes')]
#[IsGranted('ROLE_TEAM')]
class AdminNoteController extends AbstractController
{
    private const TYPES = [Note::TYPE_MEMBER, Note::TYPE_ATTENDEE, Note::TYPE_EVENT, Note::TYPE_PRODUCT, Note::TYPE_ORDER, Note::TYPE_ASSET, Note::TYPE_PURCHASE_ORDER];

    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly AttendeeRepository $attendeeRepository,
        private readonly EventRepository $eventRepository,
        private readonly ProductRepository $productRepository,
        private readonly SalesOrderRepository $salesOrderRepository,
        private readonly AssetRepository $assetRepository,
        private readonly PurchaseOrderRepository $purchaseOrderRepository,
        private readonly NoteRepository $noteRepository,
        private readonly NoteableResolver $noteableResolver,
        private readonly NoteAssignmentMailer $noteAssignmentMailer,
        private readonly ContactNoteMailer $contactNoteMailer,
        private readonly ContactQuickEmailMailer $contactQuickEmailMailer,
        private readonly NoteMentionMailer $noteMentionMailer,
        private readonly ContactWatchMailer $contactWatchMailer,
        private readonly TaskRepository $taskRepository,
    ) {}

    #[Route('/{noteableType}/{noteableId}', name: 'app_admin_note_add', requirements: ['noteableId' => '\d+'], methods: ['POST'])]
    public function add(Request $request, string $noteableType, int $noteableId, EntityManagerInterface $em, MessageBusInterface $bus): Response
    {
        if (!in_array($noteableType, self::TYPES, true)) {
            throw $this->createNotFoundException('Unknown note type.');
        }

        $noteable = $this->findNoteable($noteableType, $noteableId);
        if (!$noteable) {
            throw $this->createNotFoundException('Record not found.');
        }

        if (!$this->isCsrfTokenValid('note_add_' . $noteableType . '_' . $noteableId, $request->request->get('_csrf_token'))) {
            $this->addFlash('error', 'Access denied.');
            return $this->redirectToRoute('app_home');
        }

        $content = trim($request->request->get('content', ''));

        // "Email {address}" on the member page's add-note form — see ContactQuickEmailMailer. The
        // note's own content is stored verbatim, exactly what the admin typed — Note::$emailSubject
        // being set is what marks it as sent (_notes_panel.html.twig shows an envelope icon + the
        // subject for any note carrying one), not a text prefix baked into the content. Subject is
        // required whenever this is ticked (enforced client-side too — see _notes_panel.html.twig —
        // but checked again here since a form can always be submitted with JS disabled or bypassed).
        $wantsEmail = $noteableType === Note::TYPE_MEMBER
            && $request->request->getBoolean('emailContact')
            && $noteable->getEmail();

        $subject = trim($request->request->get('subject', ''));

        if ($wantsEmail && $subject === '') {
            $this->addFlash('error', 'Enter a subject before emailing this note.');
            return $this->redirectForNoteable($noteableType, $noteableId);
        }

        // "Schedule" beside "Email {address}": the note is saved now, and the email
        // queued on the bulk_email transport to go out at the chosen UK date/time — see
        // SendScheduledNoteEmailMessageHandler. Must be in the future.
        $scheduledFor = null;
        if ($wantsEmail && $request->request->getBoolean('scheduleEmail')) {
            $scheduledFor = \DateTimeImmutable::createFromFormat(
                '!Y-m-d H:i',
                trim($request->request->get('scheduleDate', '')) . ' ' . trim($request->request->get('scheduleTime', '')),
                new \DateTimeZone('Europe/London'),
            ) ?: null;

            if ($scheduledFor === null || $scheduledFor <= new \DateTimeImmutable()) {
                $this->addFlash('error', 'Pick a date and time in the future to schedule this email. Nothing was saved or sent.');
                return $this->redirectForNoteable($noteableType, $noteableId);
            }

            $scheduledFor = $scheduledFor->setTimezone(new \DateTimeZone('UTC'));
        }

        // Files picked on the add-note form go straight into the email (see
        // ContactQuickEmailMailer) and are never stored. Ignored unless the note is being emailed
        // now: a scheduled send happens in a later process, after the uploads are gone.
        $attachments = $wantsEmail && !$scheduledFor ? array_values(array_filter($request->files->all('attachments'))) : [];

        // CC field (prefilled with the member's second email, if any). Like attachments, only for an
        // email sent now: it isn't stored anywhere, so a scheduled send has nothing to read it back from.
        $cc = [];
        if ($wantsEmail && !$scheduledFor) {
            $cc = $this->contactQuickEmailMailer->parseCc($request->request->get('cc', ''), $noteable);
            if ($cc === null) {
                $this->addFlash('error', 'One of the CC addresses isn\'t a valid email address. Nothing was saved or sent.');
                return $this->redirectForNoteable($noteableType, $noteableId);
            }
        }

        if ($attachments && ($attachmentError = $this->contactQuickEmailMailer->attachmentError($attachments))) {
            $this->addFlash('error', $attachmentError . ' Nothing was saved or sent.');
            return $this->redirectForNoteable($noteableType, $noteableId);
        }

        // The previous turn in this thread (either side), to quote beneath the new message — see
        // ContactQuickEmailMailer. Looked up before the new note exists, so it's never its own quote.
        $previousThreadNote = $wantsEmail ? $this->noteRepository->findLatestEmailThreadNote($noteable) : null;

        if ($content !== '') {
            /** @var User $admin */
            $admin = $this->getUser();

            // The files themselves aren't kept, so the note ends with a line listing what was
            // attached as the record of it. Added to the stored note only; the email itself goes
            // out with exactly what the admin typed.
            // CC addresses aren't stored anywhere else either, so they're recorded the same way.
            $noteContent = $content;
            if ($cc) {
                $noteContent .= "\n\nCC: " . implode(', ', $cc);
            }
            if ($attachments) {
                $noteContent .= ($cc ? "\n" : "\n\n") . "Attachments: " . implode(', ', array_map(
                    static fn ($file) => $file->getClientOriginalName() . ' (' . self::formatSize((int) $file->getSize()) . ')',
                    $attachments,
                ));
            }

            $note = new Note();
            $note->setNoteable($noteable);
            $note->setContent($noteContent);
            $note->setAddedBy($admin);

            if ($wantsEmail) {
                $note->setEmailSubject($subject);
                $note->setEmailRef(EmailOpenTracking::newRef());
                $note->setEmailScheduledFor($scheduledFor);
            }

            if ($request->request->getBoolean('pinned')) {
                $note->pin($admin);
            }

            // Emailing someone (now or scheduled) starts you watching them, so you hear about
            // their reply and anything else that happens on them — see ContactWatchMailer.
            if ($wantsEmail) {
                $noteable->addWatcher($admin);
            }

            $em->persist($note);
            $em->flush();

            $this->notifyMentions($note, $request->request->all('mentions'), $content, $admin);

            // Keep whoever's handling this contact in the loop — see ContactNoteMailer. Only
            // member notes carry an assignee at all; the other four noteable types have nothing
            // to check here.
            if ($noteableType === Note::TYPE_MEMBER) {
                $target = $this->noteableResolver->resolve($note, absolute: true);
                $this->contactNoteMailer->sendNoteAdded($note, $noteable, $target, $admin);

                // Watchers hear about a quick email as an email sent (once it actually goes out —
                // SendScheduledNoteEmailMessageHandler does it for a scheduled one), not as a note.
                if (!$wantsEmail) {
                    $this->contactWatchMailer->notifyNoteAdded($noteable, $note, $admin);
                }

                if ($wantsEmail && $scheduledFor) {
                    $bus->dispatch(
                        new SendScheduledNoteEmailMessage($note->getId(), $previousThreadNote?->getId()),
                        [DelayStamp::delayUntil($scheduledFor)],
                    );
                    $this->addFlash('success', 'Note added. Email to ' . $noteable->getEmail() . ' scheduled for '
                        . $scheduledFor->setTimezone(new \DateTimeZone('Europe/London'))->format('j M Y, H:i') . '.');
                } elseif ($wantsEmail) {
                    $this->contactQuickEmailMailer->send($noteable, $subject, $content, $previousThreadNote, $attachments, $note->getEmailRef(), $admin, $cc);
                    $this->contactWatchMailer->notifyEmailSent($noteable, $subject, $noteContent, $admin);
                    $attachedNote = $attachments ? ' with ' . count($attachments) . (count($attachments) === 1 ? ' attachment' : ' attachments') : '';
                    $ccNote = $cc ? ' (CC ' . implode(', ', $cc) . ')' : '';
                    $this->addFlash('success', 'Note added and emailed to ' . $noteable->getEmail() . $ccNote . $attachedNote . '.');
                }
            }
        }

        return $this->redirectForNoteable($noteableType, $noteableId);
    }

    /**
     * Emails each team member "@"-mentioned in a new note — see NoteMentionMailer. The picker in
     * _notes_panel.html.twig submits the id of everyone chosen from its list as mentions[]; each is
     * kept only if they're still on the team and "@{their name}" is still in the text, so a mention
     * picked and then deleted before saving doesn't notify anyone. The author is never notified
     * about their own note.
     *
     * @param array<mixed> $mentionIds
     */
    private function notifyMentions(Note $note, array $mentionIds, string $content, User $author): void
    {
        $target = null;
        $ids    = array_unique(array_filter(array_map('intval', $mentionIds)));

        foreach ($ids as $id) {
            $mentioned = $this->userRepository->find($id);
            if (!$mentioned || !$mentioned->isStaff() || $mentioned === $author) {
                continue;
            }

            $name = $mentioned->getDisplayName() ?: $mentioned->getEmail();
            if (!$name || !str_contains($content, '@' . $name)) {
                continue;
            }

            $target ??= $this->noteableResolver->resolve($note, absolute: true);
            $this->noteMentionMailer->sendMentioned($note, $target, $mentioned, $author);
        }
    }

    private static function formatSize(int $bytes): string
    {
        return $bytes < 1048576
            ? max(1, (int) round($bytes / 1024)) . ' KB'
            : number_format($bytes / 1048576, 1) . ' MB';
    }

    /** Only the note's own author can delete it — except owners, who can delete any note. */
    #[Route('/{id}/delete', name: 'app_admin_note_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delete(Request $request, Note $note, EntityManagerInterface $em): Response
    {
        if (!$this->isCsrfTokenValid('note_delete_' . $note->getId(), $request->request->get('_csrf_token'))) {
            $this->addFlash('error', 'Access denied.');
            return $this->redirectToRoute('app_home');
        }

        if ($note->getAddedBy() !== $this->getUser() && !$this->isGranted('ROLE_OWNER')) {
            $this->addFlash('error', 'You can only delete notes you added.');
            return $this->redirectForNoteable($note->getNoteableType(), $note->getNoteableId());
        }

        if ($note->getEmail() !== null) {
            $this->addFlash('error', 'This note records a sent email and can\'t be deleted — it\'s part of the audit trail.');
            return $this->redirectForNoteable($note->getNoteableType(), $note->getNoteableId());
        }

        $type = $note->getNoteableType();
        $id   = $note->getNoteableId();

        $em->remove($note);
        $em->flush();

        $this->addFlash('success', 'Note deleted.');
        // A page can ask to come back to itself (a plan task's page does), as long as it's in admin.
        $back = (string) $request->request->get('returnTo', '');
        if (str_starts_with($back, '/admin/') && !str_contains($back, '//')) {
            return $this->redirect($back);
        }
        return $this->redirectForNoteable($type, $id);
    }

    #[Route('/{id}/pin', name: 'app_admin_note_pin', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function pin(Request $request, Note $note, EntityManagerInterface $em): Response
    {
        if (!$this->isCsrfTokenValid('note_pin_' . $note->getId(), $request->request->get('_csrf_token'))) {
            $this->addFlash('error', 'Access denied.');
            return $this->redirectToRoute('app_home');
        }

        if ($note->getEmail() !== null) {
            $this->addFlash('error', 'This note records a sent email and can\'t be pinned.');
            return $this->redirectForNoteable($note->getNoteableType(), $note->getNoteableId());
        }

        if ($this->isApprovalTask($note)) {
            $this->addFlash('error', 'This is a purchase order\'s approval task — approve or reject the order to clear it.');
            return $this->redirectForNoteable($note->getNoteableType(), $note->getNoteableId());
        }

        /** @var User $admin */
        $admin = $this->getUser();

        if ($note->isPinned()) {
            $note->unpin();
            $this->addFlash('success', 'Note unpinned.');
        } else {
            $note->pin($admin);
            $this->addFlash('success', 'Note pinned.');
        }

        $em->flush();

        return $this->redirectForNoteable($note->getNoteableType(), $note->getNoteableId());
    }

    /** Resolves a pinned note — distinct from unpin: keeps a record of who completed it and when. */
    #[Route('/{id}/complete', name: 'app_admin_note_complete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function complete(Request $request, Note $note, EntityManagerInterface $em): Response
    {
        if (!$this->isCsrfTokenValid('note_complete_' . $note->getId(), $request->request->get('_csrf_token'))) {
            $this->addFlash('error', 'Access denied.');
            return $this->redirectToRoute('app_home');
        }

        if ($this->isApprovalTask($note)) {
            $this->addFlash('error', 'This is a purchase order\'s approval task — approve or reject the order to clear it.');
            return $this->redirectForNoteable($note->getNoteableType(), $note->getNoteableId());
        }

        /** @var User $admin */
        $admin = $this->getUser();

        $note->complete($admin);
        $em->flush();

        $this->addFlash('success', 'Note completed.');
        return $this->redirectForNoteable($note->getNoteableType(), $note->getNoteableId());
    }

    /** Assigns (or, with an empty userId, unassigns) a pinned note to someone on staff — anyone on the team can hand a note to anyone else, or to themselves. */
    #[Route('/{id}/assign', name: 'app_admin_note_assign', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function assign(Request $request, Note $note, EntityManagerInterface $em): Response
    {
        if (!$this->isCsrfTokenValid('note_assign_' . $note->getId(), $request->request->get('_csrf_token'))) {
            $this->addFlash('error', 'Access denied.');
            return $this->redirectToRoute('app_home');
        }

        $userId = (int) $request->request->get('userId', 0);

        if (!$userId) {
            $note->setAssignedTo(null);
            $em->flush();
            $this->addFlash('success', 'Note unassigned.');
            return $this->redirectForNoteable($note->getNoteableType(), $note->getNoteableId());
        }

        $assignee = $this->userRepository->find($userId);
        $isStaff  = $assignee && $assignee->isStaff();

        if (!$isStaff) {
            $this->addFlash('error', 'Notes can only be assigned to a team member.');
            return $this->redirectForNoteable($note->getNoteableType(), $note->getNoteableId());
        }

        $note->setAssignedTo($assignee);
        $em->flush();

        /** @var User $assignedBy */
        $assignedBy = $this->getUser();
        $target     = $this->noteableResolver->resolve($note, absolute: true);
        $this->noteAssignmentMailer->sendAssigned($note, $target, $assignedBy);

        $this->addFlash('success', 'Assigned to ' . $assignee->getDisplayName() . '.');
        return $this->redirectForNoteable($note->getNoteableType(), $note->getNoteableId());
    }

    /** Staff list for the assign-note modal — team and admin only, same set as Settings > Team. */
    #[Route('/staff', name: 'app_admin_note_staff_list', methods: ['GET'])]
    public function staffList(): JsonResponse
    {
        return new JsonResponse(array_map(
            static fn(User $u) => ['id' => $u->getId(), 'name' => $u->getDisplayName() ?: $u->getEmail()],
            $this->userRepository->findTeam('firstName'),
        ));
    }

    /** A purchase order's "Approval needed" note can only be cleared by approving or rejecting the order (see PurchaseOrderService). */
    private function isApprovalTask(Note $note): bool
    {
        return $note->getNoteableType() === Note::TYPE_PURCHASE_ORDER
            && $this->purchaseOrderRepository->findByApprovalTask($note) !== null;
    }

    private function findNoteable(string $type, int $id): ?object
    {
        return match ($type) {
            Note::TYPE_MEMBER => $this->userRepository->find($id),
            Note::TYPE_ATTENDEE => $this->attendeeRepository->find($id),
            Note::TYPE_EVENT => $this->eventRepository->find($id),
            Note::TYPE_PRODUCT => $this->productRepository->find($id),
            Note::TYPE_ORDER => $this->salesOrderRepository->find($id),
            Note::TYPE_ASSET => $this->assetRepository->find($id),
            Note::TYPE_PURCHASE_ORDER => $this->purchaseOrderRepository->find($id),
            Note::TYPE_TASK => $this->taskRepository->find($id),
        };
    }

    private function redirectForNoteable(string $type, int $id): Response
    {
        return match ($type) {
            Note::TYPE_MEMBER => $this->redirectToRoute('app_admin_user_show', ['id' => $id]),
            Note::TYPE_ATTENDEE => $this->redirectToRoute('app_admin_booking_edit', ['id' => $id]),
            Note::TYPE_EVENT => $this->redirectToRoute('app_admin_event_show', ['id' => $id]),
            Note::TYPE_PRODUCT => $this->redirectToRoute('app_admin_settings_product_edit', ['id' => $id]),
            Note::TYPE_ORDER => $this->redirectToRoute('app_admin_sale_show', ['id' => $id]),
            Note::TYPE_ASSET => $this->redirectToRoute('app_admin_asset_show', ['id' => $id]),
            Note::TYPE_PURCHASE_ORDER => $this->redirectToRoute('app_admin_purchase_order_show', ['id' => $id]),
            // Task notes are added through the plan's discussion (AdminPlanController::taskDiscussion);
            // deleting one lands back on its task's board.
            Note::TYPE_TASK => ($t = $this->taskRepository->find($id)) && $t->getBoard()
                ? $this->redirect($this->generateUrl('app_admin_plan_board', ['id' => $t->getBoard()->getId()]) . '#task-' . $id)
                : $this->redirectToRoute('app_admin_plan'),
        };
    }
}
