<?php

namespace App\Service\Mailer;

use App\Entity\Note;
use App\Entity\Task;
use App\Entity\TaskFile;
use App\Entity\User;
use App\Service\TaskDiscussion;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;

/**
 * One copy of a task discussion note for one person involved (see TaskDiscussion): the new note,
 * a summary of the task, links to all its files, and every earlier note, oldest first. It comes from the usual address
 * under the author's name, so a reply goes to the inbox that forwards it to the inbound webhook.
 * The ref line at the foot brings the reply back to the task. Every note on a task uses the same
 * subject and a References header naming the task, so mail clients thread them. The headers also
 * ask autoresponders not to answer, so an out-of-office can't start a loop.
 */
class TaskNoteMailer
{
    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly Environment $twig,
        #[Autowire('%env(MAILER_FROM)%')] private readonly string $mailerFrom,
    ) {}

    /**
     * @param Note[] $history Earlier notes, oldest first.
     * @param User[] $involved Everyone the note goes to, the author included, for the summary.
     * @param TaskFile[] $files Every file on the task, linked for download (signing in to admin).
     * @param TaskFile[] $noteFiles Those that came with this note, named under it.
     * @param string|null $intro Why it's come to this person when it isn't the discussion going to everyone ("Sam mentioned you…").
     */
    public function send(Task $task, Note $note, User $author, User $recipient, array $history, array $involved, string $subject, string $ref, array $files = [], array $noteFiles = [], ?string $intro = null): void
    {
        $board = $task->getBoard();
        $taskUrl = $this->urlGenerator->generate('app_admin_plan_board', ['id' => $board->getId()], UrlGeneratorInterface::ABSOLUTE_URL) . '#task-' . $task->getId();
        $domain = substr($this->mailerFrom, strrpos($this->mailerFrom, '@') + 1);
        $authorName = trim($author->getFirstName() ?? '') ?: $author->getDisplayName();

        $vars = [
            'task'     => $task,
            'note'     => $note,
            'author'   => $author,
            'history'  => $history,
            'involved' => $involved,
            'taskUrl'  => $taskUrl,
            'ref'      => $ref,
            'files'    => array_map(fn (TaskFile $f) => ['file' => $f, 'url' => $this->fileUrl($f)], $files),
            'noteFiles' => array_map(fn (TaskFile $f) => ['file' => $f, 'url' => $this->fileUrl($f)], $noteFiles),
            'marker'   => TaskDiscussion::REPLY_MARKER,
            'intro'    => $intro,
        ];

        $email = (new TemplatedEmail())
            ->from(new Address($this->mailerFrom, $authorName . ' (Cardigan Climbing)'))
            ->to(new Address($recipient->getEmail(), $recipient->getDisplayName()))
            ->subject($subject)
            // The blank template, as for one-to-one emails, with no `user` (that would add a
            // contact's ywal-u ref). Its HTML body is rendered here; the text version is our own.
            ->htmlTemplate('email/bulk_blank.html.twig')
            ->context([
                'subject' => $subject,
                'body'    => trim($this->twig->render('email/_task_note_body.html.twig', $vars)),
            ])
            ->text($this->twig->render('email/task_note.txt.twig', $vars));

        $headers = $email->getHeaders();
        $headers->addIdHeader('References', 'task-' . $task->getId() . '@' . $domain);
        $headers->addTextHeader('Auto-Submitted', 'auto-generated');
        $headers->addTextHeader('X-Auto-Response-Suppress', 'All');

        $this->mailer->send($email);
    }

    private function fileUrl(TaskFile $file): string
    {
        return $this->urlGenerator->generate('app_admin_plan_task_file', ['id' => $file->getTask()->getId(), 'fileId' => $file->getId()], UrlGeneratorInterface::ABSOLUTE_URL);
    }
}
