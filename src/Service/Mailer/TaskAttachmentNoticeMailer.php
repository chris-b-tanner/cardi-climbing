<?php

namespace App\Service\Mailer;

use App\Entity\Task;
use App\Entity\User;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Tells whoever replied to a task email that some of their attachments weren't added to the task
 * (WebhookController::taskReply()): images, which are left off email replies so signatures don't
 * pile up on tasks, or files of the wrong type or size. A short personal note in the blank
 * template, sent only to them, as a reply to their email. It carries no task ref, and it's marked
 * as an automatic reply, so answering it can't add to the task or start a loop.
 */
class TaskAttachmentNoticeMailer
{
    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly UrlGeneratorInterface $urlGenerator,
        #[Autowire('%env(MAILER_FROM)%')]      private readonly string $mailerFrom,
        #[Autowire('%env(MAILER_FROM_NAME)%')] private readonly string $mailerFromName,
    ) {}

    /**
     * @param list<array{name: string, reason: string}> $rejected
     * @param bool $noteAdded Whether the rest of their reply made it onto the task.
     * @param string|null $inReplyTo The Message-ID of their reply, so this threads under it.
     */
    public function send(User $to, Task $task, array $rejected, bool $noteAdded, ?string $subject, ?string $inReplyTo): void
    {
        if (!$to->getEmail() || !$rejected) {
            return;
        }
        $discussionUrl = $this->urlGenerator->generate('app_admin_plan_task_discussion', ['id' => $task->getId()], UrlGeneratorInterface::ABSOLUTE_URL);
        $subject = $subject ? (preg_match('/^re:/i', $subject) ? $subject : 'Re: ' . $subject) : 'Re: Task: ' . $task->getTitle();
        $vars = [
            'name'          => trim($to->getFirstName() ?? '') ?: $to->getDisplayName(),
            'task'          => $task,
            'rejected'      => $rejected,
            'discussionUrl' => $discussionUrl,
            'noteAdded'     => $noteAdded,
        ];

        $email = (new TemplatedEmail())
            ->from(new Address($this->mailerFrom, $this->mailerFromName))
            ->to(new Address($to->getEmail(), $to->getDisplayName()))
            ->subject($subject)
            ->htmlTemplate('email/bulk_blank.html.twig')
            ->context([
                'subject' => $subject,
                'body'    => trim($this->renderBody($vars)),
            ])
            ->textTemplate('email/task_attachment_notice.txt.twig');
        $email->context($email->getContext() + $vars);

        $headers = $email->getHeaders();
        if ($inReplyTo && preg_match('/<[^<>\s]+@[^<>\s]+>/', $inReplyTo, $m)) {
            $headers->addTextHeader('In-Reply-To', $m[0]);
            $headers->addTextHeader('References', $m[0]);
        }
        $headers->addTextHeader('Auto-Submitted', 'auto-replied');
        $headers->addTextHeader('X-Auto-Response-Suppress', 'All');

        $this->mailer->send($email);
    }

    /** The HTML body for the blank template, one element per line as it needs. */
    private function renderBody(array $vars): string
    {
        $e = static fn (string $s) => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $lines = ['<p style="margin:0 0 16px;">Hi ' . $e($vars['name']) . ',</p>'];
        $count = count($vars['rejected']);
        $lines[] = '<p style="margin:0 0 16px;">' . ($count === 1 ? 'Your attachment' : 'These attachments') . ' on your reply to &ldquo;' . $e($vars['task']->getTitle()) . '&rdquo; ' . ($count === 1 ? 'wasn&rsquo;t' : 'weren&rsquo;t') . ' added to the task:</p>';
        $items = array_map(static fn (array $r) => '<li style="margin:0 0 6px;"><strong>' . $e($r['name']) . '</strong>: ' . $e($r['reason']) . '</li>', $vars['rejected']);
        $lines[] = '<ul style="margin:0 0 16px;padding-left:20px;">' . implode('', $items) . '</ul>';
        $lines[] = '<p style="margin:0 0 16px;">If ' . ($count === 1 ? 'it&rsquo;s' : 'they&rsquo;re') . ' needed on the task, attach ' . ($count === 1 ? 'it' : 'them') . ' in the task&rsquo;s discussion instead: <a href="' . $e($vars['discussionUrl']) . '">open the discussion</a>.' . ($vars['noteAdded'] ? ' Your reply itself was added as usual.' : '') . '</p>';
        $lines[] = '<p style="margin:0;">' . $e($this->mailerFromName) . '</p>';

        return implode("\n", $lines);
    }
}
