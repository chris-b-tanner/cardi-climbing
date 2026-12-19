<?php

namespace App\Service;

use App\Entity\Note;
use App\Entity\Task;
use App\Entity\TaskFile;
use App\Entity\User;
use App\Repository\NoteRepository;
use App\Repository\TaskRepository;
use App\Repository\UserRepository;
use App\Service\Mailer\TaskNoteMailer;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * A plan task's discussion: notes on the task (Note::TYPE_TASK) that can go out by email to
 * everyone involved (its assignee and linked people), with replies coming back in as new notes.
 *
 * Adding a note (add()):
 * - Anyone "@"-mentioned who isn't involved yet is linked to the task, so they're in from then on.
 * - The author is linked too, emailed or not, so they hear the replies. Emailed, everyone involved except the author
 *   gets their own copy (TaskNoteMailer): the note, a summary of the task and every earlier note, oldest first.
 *   Nobody sees anyone else's address, and "reply all" can't skip the task. Every email links to
 *   all the task's files; any that came with this note ($files) are saved with it first.
 * - Without email, only the people mentioned get it (notify()), as a task email too.
 * Every email about a task note is this one task email, in the blank template, whatever sends it:
 * NoteMentionMailer and NoteAssignmentMailer hand task notes to notifyAbout().
 *
 * Replies: each email carries a signed "ywal-task-{task id}-{recipient id}-{sig}" ref line (ref()),
 * so a reply names both the task and who it was sent to. A reply goes to the
 * usual inbox, which forwards it to Postmark's inbound webhook like the contact replies
 * (WebhookController::inbound()). The ref finds the task. Only a team member's reply is accepted.
 * replyText() cuts the quoted email below the new text, and the reply goes through add() with email
 * on, so it's stored and sent to everyone else involved. The conversation can happen entirely by
 * email and still be recorded on the task.
 */
class TaskDiscussion
{
    /** Stands at the top of every task email; anything from here down in a reply is the quoted original. */
    public const REPLY_MARKER = 'Reply above this line to add to the task';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly NoteRepository $noteRepository,
        private readonly UserRepository $userRepository,
        private readonly TaskNoteMailer $taskNoteMailer,
        private readonly TaskRepository $taskRepository,
        private readonly LoggerInterface $logger,
        #[Autowire('%kernel.secret%')] private readonly string $secret,
        #[Autowire('%env(MAILER_FROM)%')] private readonly string $mailerFrom,
    ) {}

    /**
     * Saves a note on the task and, if $email, sends it to everyone else involved.
     *
     * @param int[]|null $mentionIds From the note form's "@" picker (mentions[]). Null means scan
     *                               the text for any team member's "@{name}", as for an emailed reply.
     * @param TaskFile[] $files Just uploaded with this note (TaskFileUploader), not yet saved.
     * @return array{note: Note, emailed: User[], failed: User[], added: User[]}
     */
    public function add(Task $task, User $author, string $content, ?array $mentionIds, bool $email, ?string $subject = null, array $files = []): array
    {
        $added = [];
        $mentioned = $this->mentionedIn($content, $mentionIds, $author);
        foreach ($mentioned as $user) {
            if (!$this->isInvolved($task, $user)) {
                $task->addContact($user);
                $added[] = $user;
            }
        }
        // Whoever adds to the discussion, emailed or not, is involved from then on, so they hear the replies.
        if ($author->isStaff() && !$this->isInvolved($task, $author)) {
            $task->addContact($author);
        }

        $history = $email ? $this->noteRepository->findForTask($task->getId()) : [];   // oldest first

        $note = (new Note())
            ->setNoteable($task)
            ->setContent($content)
            ->setAddedBy($author);
        if ($email) {
            $note->setEmailSubject($subject ?: $this->subjectFor($task));
        }
        $this->em->persist($note);
        foreach ($files as $file) {
            $file->setNote($note);
            if (!$task->getFiles()->contains($file)) {
                $task->getFiles()->add($file);
            }
            $this->em->persist($file);
        }
        $this->em->flush();

        $emailed = $failed = [];
        if ($email) {
            $involved = $this->involved($task);
            $allFiles = $task->getFiles()->toArray();
            foreach ($involved as $recipient) {
                if ($recipient === $author) {
                    continue;
                }
                try {
                    $this->taskNoteMailer->send($task, $note, $author, $recipient, $history, $involved, $this->subjectFor($task), $this->ref($task, $recipient), $allFiles, $files);
                    $emailed[] = $recipient;
                } catch (\Throwable $e) {
                    $this->logger->error('Task note email to {email} failed: {message}', ['email' => $recipient->getEmail(), 'message' => $e->getMessage(), 'task' => $task->getId()]);
                    $failed[] = $recipient;
                }
            }
        } else {
            foreach ($mentioned as $user) {
                try {
                    $this->notify($task, $note, $user, $this->nameOf($author) . ' mentioned you on this task.', $files);
                } catch (\Throwable $e) {
                    $this->logger->error('Task mention email to {email} failed: {message}', ['email' => $user->getEmail(), 'message' => $e->getMessage()]);
                }
            }
        }

        return ['note' => $note, 'emailed' => $emailed, 'failed' => $failed, 'added' => $added];
    }

    /**
     * Sends one task note to one person, as the discussion emails do (the blank template, the task
     * summary, its files and the earlier notes, and a ref so their reply comes back to the task),
     * with $intro saying why it's come to them. Mentions and assignments use this.
     *
     * @param TaskFile[] $noteFiles Files that came with the note, if known.
     */
    public function notify(Task $task, Note $note, User $recipient, string $intro, array $noteFiles = []): void
    {
        if (!$recipient->getEmail() || $this->isOwnAddress($recipient->getEmail())) {
            return;
        }
        $author  = $note->getAddedBy() ?? $recipient;
        $history = array_values(array_filter(
            $this->noteRepository->findForTask($task->getId()),
            static fn (Note $n) => $n !== $note && $n->getId() < $note->getId(),
        ));
        if (!$noteFiles) {
            $noteFiles = array_values($task->getFiles()->filter(static fn (TaskFile $f) => $f->getNote() === $note)->toArray());
        }

        $this->taskNoteMailer->send($task, $note, $author, $recipient, $history, $this->involved($task), $this->subjectFor($task),
            $this->ref($task, $recipient), $task->getFiles()->toArray(), $noteFiles, $intro);
    }

    /**
     * For mailers handed any kind of note: if it's a task note (and the task still exists), sends it
     * with notify() and returns true; otherwise false, and the caller sends its usual email.
     */
    public function notifyAbout(Note $note, User $recipient, string $intro): bool
    {
        if ($note->getNoteableType() !== Note::TYPE_TASK) {
            return false;
        }
        $task = $this->taskRepository->find($note->getNoteableId());
        if (!$task) {
            return false;
        }
        $this->notify($task, $note, $recipient, $intro);

        return true;
    }

    public function nameOf(User $user): string
    {
        return $user->getDisplayName() ?: (string) $user->getEmail();
    }

    /**
     * Everyone involved in the task who can be emailed: the assignee, then the linked people.
     *
     * @return User[]
     */
    public function involved(Task $task): array
    {
        $people = [];
        foreach (array_merge([$task->getAssignee()], $task->getContacts()->toArray()) as $user) {
            if ($user && $user->getEmail() && $user->isStaff() && !$this->isOwnAddress($user->getEmail())) {
                $people[$user->getId()] = $user;
            }
        }

        return array_values($people);
    }

    /** The address task emails come from, and replies go back to: never a recipient or a reply's author. */
    public function isOwnAddress(string $email): bool
    {
        return strcasecmp(trim($email), trim($this->mailerFrom)) === 0;
    }

    public function isInvolved(Task $task, User $user): bool
    {
        return $task->getAssignee() === $user || $task->getContacts()->contains($user);
    }

    /** One subject per task, so each mail client keeps the whole discussion in one thread. */
    public function subjectFor(Task $task): string
    {
        return 'Task: ' . $task->getTitle();
    }

    /**
     * The line in a task email that brings a reply back to this task, naming who it was sent to so
     * the reply can be credited to them even when it arrives from another address. Signed, so it
     * can't be made up for another task or person.
     */
    public function ref(Task $task, User $recipient): string
    {
        return sprintf('ywal-task-%d-%d-%s', $task->getId(), $recipient->getId(), $this->signature($task->getId(), $recipient->getId()));
    }

    /**
     * The task (and, from refs carrying one, the recipient) named by a correctly signed ref anywhere
     * in this text, or null. Also reads the first emails' "ywal-task-{id}-{sig}", which had no recipient.
     *
     * @return array{task: int, user: ?int}|null
     */
    public function parseRef(string $text): ?array
    {
        if (!preg_match_all('/ywal-task-(\d+)-(?:(\d+)-)?([a-f0-9]{10})\b/i', $text, $matches, PREG_SET_ORDER)) {
            return null;
        }
        foreach ($matches as $m) {
            $taskId = (int) $m[1];
            $userId = $m[2] !== '' ? (int) $m[2] : null;
            if (hash_equals($this->signature($taskId, $userId), strtolower($m[3]))) {
                return ['task' => $taskId, 'user' => $userId];
            }
        }

        return null;
    }

    /**
     * Just the new text of an emailed reply: everything above the quoted original. Stops at our
     * own marker line, an "On … wrote:" line (also when Gmail wraps it onto two lines, and the Welsh
     * "Ar … ysgrifennodd …:"), Outlook's "From:/Sent:" header or "Original Message" line, or a "-- "
     * signature. Quoted ("> ") lines and any stray ref line are dropped.
     */
    public function replyText(string $body): string
    {
        $lines = preg_split('/\R/', $body);
        $out = [];
        foreach ($lines as $i => $line) {
            $t = trim($line);
            $next = trim($lines[$i + 1] ?? '');
            if (stripos($t, self::REPLY_MARKER) !== false
                || preg_match('/^On\b.{0,250}\bwrote:$/i', $t)
                || (preg_match('/^On\b/i', $t) && preg_match('/^.{0,120}\bwrote:$/i', $next))
                || preg_match('/^Ar\b.{0,250}\bysgrifennodd\b.{0,200}:$/iu', $t)
                || preg_match('/^-{2,}\s*Original Message\s*-{2,}$/i', $t)
                || (preg_match('/^\*?From:\*?\s/i', $t) && preg_match('/^\*?(Sent|Date):\*?\s/i', $next))
                || $t === '--' || $line === '-- '
                || preg_match('/^_{10,}$/', $t)) {
                break;
            }
            if (str_starts_with($t, '>') || preg_match('/^ywal-task-[\d-]+[a-f0-9]{10}$/i', $t)) {
                continue;
            }
            $out[] = rtrim($line);
        }

        return trim(implode("\n", $out));
    }

    /**
     * The team members named with "@{name}" in the text, the author aside. With $ids, only those
     * picked from the "@" menu (and still in the text); without, any team member's name.
     *
     * @param int[]|null $ids
     * @return User[]
     */
    private function mentionedIn(string $content, ?array $ids, User $author): array
    {
        if ($ids !== null) {
            $ids = array_unique(array_filter(array_map('intval', $ids)));
            $candidates = $ids ? $this->userRepository->findBy(['id' => $ids]) : [];
        } else {
            $candidates = str_contains($content, '@') ? $this->userRepository->findTeam() : [];
        }

        $found = [];
        foreach ($candidates as $user) {
            $name = $user->getDisplayName() ?: $user->getEmail();
            if ($user !== $author && $user->isStaff() && $name && mb_stripos($content, '@' . $name) !== false) {
                $found[$user->getId()] = $user;
            }
        }

        return array_values($found);
    }

    private function signature(int $taskId, ?int $userId = null): string
    {
        return substr(hash_hmac('sha256', 'task-reply-' . $taskId . ($userId !== null ? '-' . $userId : ''), $this->secret), 0, 10);
    }
}
