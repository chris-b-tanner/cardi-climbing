<?php

namespace App\Controller\Api;

use App\Entity\Task;
use App\Entity\TaskFile;
use App\Entity\User;
use App\Repository\NoteRepository;
use App\Repository\TaskRepository;
use App\Repository\UserRepository;
use App\Service\Mailer\EmailOpenTracking;
use App\Service\Mailer\ContactReplyMailer;
use App\Service\Mailer\ContactWatchMailer;
use App\Service\Mailer\TaskAttachmentNoticeMailer;
use App\Service\TaskDiscussion;
use App\Service\TaskFileUploader;
use App\Service\UserService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Also the landing point for the "ywal-u-{id}" reply-tracking scheme: every email sent from the
 * compose window carries a "ywal-u-{recipient's user id}" line in its footer (see
 * templates/email/bulk*.twig). A Gmail filter on that address auto-forwards any reply quoting it
 * to this same Postmark inbound endpoint — see inbound() below, which checks for that ref before
 * falling back to the generic from-email matching used for everything else forwarded here.
 *
 * Replies to a plan task's discussion emails come in the same way, carrying a signed
 * "ywal-task-{task}-{recipient}-{sig}" ref instead (see TaskDiscussion). Those are checked first: see taskReply().
 * The Gmail filter has to forward those too.
 */
class WebhookController extends AbstractController
{
    private const FORWARD_MARKERS = [
        '---------- Forwarded message',
        'Begin forwarded message',
        '-----Original Message-----',
        'Forwarded message',
    ];

    /**
     * An image attached to a task reply is never added (signatures, logos and social icons come as
     * images). One this big was probably meant, though, so the sender is told it wasn't added.
     */
    private const INTENDED_IMAGE_BYTES = 100 * 1024;

    public function __construct(
        private readonly string $webhookSecret,
    ) {}

    #[Route('/webhook/inbound/{secret}', name: 'app_webhook_inbound', methods: ['POST'])]
    public function inbound(
        Request $request,
        string $secret,
        UserService $userService,
        UserRepository $userRepository,
        ContactReplyMailer $contactReplyMailer,
        ContactWatchMailer $contactWatchMailer,
        TaskDiscussion $taskDiscussion,
        TaskRepository $taskRepository,
        TaskFileUploader $taskFileUploader,
        TaskAttachmentNoticeMailer $attachmentNoticeMailer,
        LoggerInterface $logger,
    ): JsonResponse {
        if (!hash_equals($this->webhookSecret, $secret)) {
            return new JsonResponse(['error' => 'Unauthorized'], 401);
        }

        $payload = json_decode($request->getContent(), true);

        if (!is_array($payload)) {
            return new JsonResponse(['error' => 'Invalid payload'], 400);
        }

        $textBody = trim($payload['TextBody'] ?? '');

        // A reply to a task discussion email: the ref may only be in the quoted HTML if the reply was
        // written in HTML, so both bodies are searched.
        $taskRef = $taskDiscussion->parseRef($textBody . "\n" . strip_tags((string) ($payload['HtmlBody'] ?? '')));
        if ($taskRef !== null) {
            $result = $this->taskReply($payload, $textBody, $taskRef, $taskDiscussion, $taskRepository, $userService, $userRepository, $taskFileUploader, $attachmentNoticeMailer, $logger);
            $data = json_decode($result->getContent(), true);
            if (($data['status'] ?? '') === 'ignored') {
                $logger->warning('Task reply not added: {reason}', ['reason' => $data['reason'] ?? '?', 'ref' => $taskRef, 'from' => $payload['FromFull']['Email'] ?? $payload['From'] ?? null, 'subject' => $payload['Subject'] ?? null]);
            } else {
                $logger->info('Task reply added', ['ref' => $taskRef, 'note' => $data['note'] ?? null]);
            }
            return $result;
        }

        $trackedUserId = $this->extractTrackedUserId($textBody);
        if ($trackedUserId !== null) {
            $trackedUser = $userRepository->find($trackedUserId);
            if ($trackedUser !== null) {
                $replyText = $this->stripForwardHeader($textBody);
                if ($replyText !== '') {
                    // Stamped onto the note as Note::$emailSubject — keeps the ad hoc email
                    // thread's subject current from whichever side spoke last, so the admin's next
                    // reply defaults to "Re: {this}" rather than a stale one — see
                    // ContactQuickEmailMailer / NoteRepository::findLatestEmailThreadNote().
                    $subject = trim($payload['Subject'] ?? '') ?: null;
                    $userService->addNote($trackedUser, 'Email reply: ' . $replyText, null, null, $subject);
                    $contactReplyMailer->sendReplyNotification($trackedUser, $replyText);
                    $contactWatchMailer->notifyReply($trackedUser, $replyText);
                }
                return new JsonResponse(['status' => 'noted', 'id' => $trackedUser->getId()]);
            }
            // Tracked user no longer exists — fall through to the generic from-email handling below.
        }

        $original = $this->parseForwardedSender($payload['TextBody'] ?? '');

        if ($original !== null) {
            $fromEmail = $original['email'];
            $fromName  = $original['name'];
        } else {
            $fromEmail = strtolower(trim($payload['FromFull']['Email'] ?? $payload['From'] ?? ''));
            $fromName  = trim($payload['FromFull']['Name'] ?? '');
        }

        if (!$fromEmail || !filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
            return new JsonResponse(['error' => 'No valid sender email in payload'], 422);
        }

        $user = $userService->findExistingByEmail($fromEmail);

        if ($user !== null) {
            if ($textBody !== '') {
                $userService->addNote($user, $textBody);
                $contactWatchMailer->notifyReply($user, $textBody);
            }
            return new JsonResponse(['status' => 'noted', 'id' => $user->getId()]);
        }

        if ($fromName !== '') {
            $parts     = explode(' ', $fromName, 2);
            $firstName = $parts[0];
            $lastName  = $parts[1] ?? null;
        } else {
            $firstName = 'Anon ' . (new \DateTimeImmutable())->format('j M Y');
            $lastName  = null;
        }

        $user = $userService->createContact(
            email: $fromEmail,
            firstName: $firstName,
            lastName: $lastName,
            noteContent: 'Contact added via inbound email from ' . $fromEmail . '.',
        );

        if ($textBody !== '') {
            $userService->addNote($user, $textBody);
        }

        return new JsonResponse(['status' => 'created', 'id' => $user->getId()]);
    }

    /**
     * Postmark's open-tracking webhook — set it up on each message stream (transactional and
     * broadcast) pointing at this URL, with open tracking switched on for the stream. Finds the
     * note the email was recorded on by the ref sent as metadata (see EmailOpenTracking) and
     * marks it opened. Anything it can't match — an email sent before tracking existed, or one
     * that was never recorded on a note — gets a 200 anyway, so Postmark doesn't keep retrying it.
     */
    #[Route('/webhook/postmark-open/{secret}', name: 'app_webhook_postmark_open', methods: ['POST'])]
    public function postmarkOpen(Request $request, string $secret, NoteRepository $noteRepository, EntityManagerInterface $em): JsonResponse
    {
        if (!hash_equals($this->webhookSecret, $secret)) {
            return new JsonResponse(['error' => 'Unauthorized'], 401);
        }

        $payload = json_decode($request->getContent(), true);

        if (!is_array($payload) || ($payload['RecordType'] ?? null) !== 'Open') {
            return new JsonResponse(['status' => 'ignored']);
        }

        $ref  = $payload['Metadata'][EmailOpenTracking::METADATA_KEY] ?? null;
        $note = is_string($ref) && $ref !== '' ? $noteRepository->findOneBy(['emailRef' => $ref]) : null;

        if ($note === null) {
            return new JsonResponse(['status' => 'unmatched']);
        }

        try {
            $openedAt = (new \DateTimeImmutable($payload['ReceivedAt'] ?? 'now'))->setTimezone(new \DateTimeZone('UTC'));
        } catch (\Exception) {
            $openedAt = new \DateTimeImmutable();
        }

        $note->recordEmailOpen($openedAt);
        $em->flush();

        return new JsonResponse(['status' => 'recorded', 'id' => $note->getId()]);
    }

    /**
     * Adds a reply to a task discussion email to the task as a note, and sends it to everyone else
     * involved (TaskDiscussion::add()). It's credited to the sender if they're on the team; if not
     * (a reply from another address, or one the inbox's forwarding shows as from itself), to the
     * team member the ref says it was sent to. Anything else, an autoresponder's included, gets a
     * 200 so Postmark doesn't retry it, and is dropped (and logged by inbound()).
     *
     * Its attachments go on the task with the note (replyAttachments()), images aside. If any were
     * turned away (a sizeable image, a file of the wrong type or too large), the sender gets a short
     * email saying which (TaskAttachmentNoticeMailer). A reply of only attachments gets a note saying
     * what was attached.
     *
     * @param array{task: int, user: ?int} $ref
     */
    private function taskReply(array $payload, string $textBody, array $ref, TaskDiscussion $taskDiscussion, TaskRepository $taskRepository, UserService $userService, UserRepository $userRepository, TaskFileUploader $uploader, TaskAttachmentNoticeMailer $noticeMailer, LoggerInterface $logger): JsonResponse
    {
        $task = $taskRepository->find($ref['task']);
        if ($task === null || $task->getBoard() === null) {
            return new JsonResponse(['status' => 'ignored', 'reason' => 'task not found']);
        }

        if ($this->isAutoReply($payload)) {
            return new JsonResponse(['status' => 'ignored', 'reason' => 'automatic reply']);
        }

        $original  = $this->parseForwardedSender($textBody);
        $fromEmail = $original['email'] ?? strtolower(trim($payload['FromFull']['Email'] ?? $payload['From'] ?? ''));
        $fromOwn   = $taskDiscussion->isOwnAddress($fromEmail);
        $user      = $fromEmail !== '' && !$fromOwn ? $userService->findExistingByEmail($fromEmail) : null;
        if ($user === null || !$user->isStaff()) {
            $user = $ref['user'] !== null ? $userRepository->find($ref['user']) : null;
        }
        if ($user === null || !$user->isStaff()) {
            return new JsonResponse(['status' => 'ignored', 'reason' => $fromOwn ? 'from our own address, and no recipient in the ref' : 'not from a team member']);
        }
        // Our own task email coming back round unanswered (say the inbox is also someone's address)
        // mustn't loop: a real reply has text above the quoted email, so it's caught below as empty.

        // Postmark's own cut of the reply is best when there's no forwarding wrapper; otherwise cut ours.
        $stripped = trim((string) ($payload['StrippedTextReply'] ?? ''));
        $body     = $original === null && $stripped !== '' ? $stripped : $this->stripForwardHeader($textBody);
        $reply    = $taskDiscussion->replyText($body);
        [$files, $rejected] = $this->replyAttachments($payload, $task, $user, $uploader);

        $tell = function (bool $noteAdded) use ($noticeMailer, $logger, $user, $task, $rejected, $payload): void {
            if (!$rejected) {
                return;
            }
            try {
                $noticeMailer->send($user, $task, $rejected, $noteAdded, trim($payload['Subject'] ?? '') ?: null, $this->headerValue($payload, 'Message-ID'));
            } catch (\Throwable $e) {
                $logger->error('Task attachment notice to {email} failed: {message}', ['email' => $user->getEmail(), 'message' => $e->getMessage(), 'task' => $task->getId()]);
            }
        };

        if ($reply === '' && !$files) {
            $tell(false);
            return new JsonResponse(['status' => 'ignored', 'reason' => 'empty reply', 'rejected' => count($rejected)]);
        }
        if ($reply === '') {
            $reply = 'Attached ' . implode(', ', array_map(static fn (TaskFile $f) => $f->getOriginalFilename(), $files)) . '.';
        }

        $result = $taskDiscussion->add($task, $user, $reply, null, true, trim($payload['Subject'] ?? '') ?: null, $files);
        $tell(true);

        return new JsonResponse(['status' => 'noted', 'task' => $task->getId(), 'note' => $result['note']->getId(), 'emailed' => count($result['emailed']), 'files' => count($files), 'rejected' => count($rejected)]);
    }

    /**
     * Stores a task reply's attachments (Postmark's Attachments: Name, base64 Content, ContentType,
     * ContentLength) for the task. Images are left off: small ones (signatures, logos) quietly, larger
     * ones as turned away so the sender hears. The type is read from the content, not the sender's
     * label. Files of a type tasks don't take, or too large, are turned away too.
     *
     * @return array{0: TaskFile[], 1: list<array{name: string, reason: string}>}
     */
    private function replyAttachments(array $payload, Task $task, User $user, TaskFileUploader $uploader): array
    {
        $files = $rejected = [];
        foreach ($payload['Attachments'] ?? [] as $attachment) {
            $name    = $uploader->cleanName((string) ($attachment['Name'] ?? ''));
            $content = base64_decode((string) ($attachment['Content'] ?? ''), true);
            if ($content === false || $content === '') {
                continue;
            }
            $mime = TaskFileUploader::detectMime($content);
            if (str_starts_with($mime, 'image/') || str_starts_with(strtolower((string) ($attachment['ContentType'] ?? '')), 'image/')) {
                if (strlen($content) >= self::INTENDED_IMAGE_BYTES) {
                    $rejected[] = ['name' => $name, 'reason' => 'images sent by email aren\'t added to tasks (that keeps email signatures off them)'];
                }
                continue;
            }
            if (strlen($content) > TaskFileUploader::MAX_UPLOAD_BYTES) {
                $rejected[] = ['name' => $name, 'reason' => 'it\'s over 15MB, the most a task file can be'];
                continue;
            }
            if (!TaskFileUploader::isAllowedType($mime)) {
                $rejected[] = ['name' => $name, 'reason' => 'tasks only take PDFs, Office and OpenDocument files, text, CSV and zip files'];
                continue;
            }
            $result = $uploader->uploadContent($task, $name, $content, $user);
            if ($result instanceof TaskFile) {
                $files[] = $result;
            } else {
                $rejected[] = ['name' => $name, 'reason' => 'it couldn\'t be saved just then'];
            }
        }

        return [$files, $rejected];
    }

    /** The first value of an email header in Postmark's payload, or null. */
    private function headerValue(array $payload, string $name): ?string
    {
        foreach ($payload['Headers'] ?? [] as $header) {
            if (strcasecmp((string) ($header['Name'] ?? ''), $name) === 0) {
                return (string) ($header['Value'] ?? '');
            }
        }

        return null;
    }

    /** An out-of-office or other automatic answer, going by its headers and subject. */
    private function isAutoReply(array $payload): bool
    {
        foreach ($payload['Headers'] ?? [] as $header) {
            $name  = strtolower((string) ($header['Name'] ?? ''));
            $value = strtolower(trim((string) ($header['Value'] ?? '')));
            // Not "auto-forwarded": that's how a reply arrives from the inbox's own forwarding.
            if (($name === 'auto-submitted' && (str_starts_with($value, 'auto-replied') || str_starts_with($value, 'auto-generated')))
                || in_array($name, ['x-autoreply', 'x-autorespond'], true)
                || ($name === 'precedence' && in_array($value, ['auto_reply', 'bulk', 'junk', 'list'], true))) {
                return true;
            }
        }

        return (bool) preg_match('/^(auto(matic)?[ -]?reply|out of (the )?office|auto:|ateb awtomatig)/i', trim((string) ($payload['Subject'] ?? '')));
    }

    private function parseForwardedSender(string $text): ?array
    {
        if (!$this->hasForwardMarker($text)) {
            return null;
        }

        // From: Display Name <email@example.com>
        if (preg_match('/^From:\s*"?([^"<\n]+?)"?\s*<([^>@\s]+@[^>\s]+)>/mi', $text, $m)) {
            return ['name' => trim($m[1]), 'email' => strtolower(trim($m[2]))];
        }

        // From: email@example.com  (no display name)
        if (preg_match('/^From:\s*([^\s<\n]+@[^\s\n]+)/mi', $text, $m)) {
            return ['name' => '', 'email' => strtolower(trim($m[1]))];
        }

        return null;
    }

    private function hasForwardMarker(string $text): bool
    {
        foreach (self::FORWARD_MARKERS as $marker) {
            if (stripos($text, $marker) !== false) {
                return true;
            }
        }

        return false;
    }

    /** Looks for the "ywal-u-{id}" ref line this app's own outbound compose emails carry — see the class docblock. */
    private function extractTrackedUserId(string $text): ?int
    {
        if (preg_match('/ywal-u-(\d+)/i', $text, $m)) {
            return (int) $m[1];
        }

        return null;
    }

    /**
     * Drops Gmail/Outlook's own "---------- Forwarded message ---------" header block (the
     * marker line plus the From/Date/Subject/To lines under it) so the note left behind is the
     * member's actual reply text, not the mechanics of how it got to us. Deliberately doesn't try
     * to strip the deeper "On ... wrote:" quoted-original tail below that — that's a much fuzzier
     * boundary to detect reliably, and it's still useful context to see what they were replying to.
     */
    private function stripForwardHeader(string $text): string
    {
        if (!$this->hasForwardMarker($text)) {
            return trim($text);
        }

        $lines      = explode("\n", $text);
        $bodyStart  = null;
        $sawMarker  = false;

        foreach ($lines as $i => $line) {
            if (!$sawMarker) {
                foreach (self::FORWARD_MARKERS as $marker) {
                    if (stripos($line, $marker) !== false) {
                        $sawMarker = true;
                        continue 2;
                    }
                }
                continue;
            }

            // First blank line after the marker ends the From/Date/Subject/To header block.
            if (trim($line) === '') {
                $bodyStart = $i + 1;
                break;
            }
        }

        if ($bodyStart === null) {
            return trim($text);
        }

        return trim(implode("\n", array_slice($lines, $bodyStart)));
    }
}
