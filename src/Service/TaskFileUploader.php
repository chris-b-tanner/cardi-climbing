<?php

namespace App\Service;

use App\Entity\Task;
use App\Entity\TaskFile;
use App\Entity\User;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Uploads a file for a plan task to S3 under `task-files/{task id}/` and makes the TaskFile for it.
 * Private, like AssetFileUploader's: every download goes through a short-lived presigned URL, handed
 * out by AdminPlanController::taskFileDownload() to someone signed in, so the links in task emails
 * are safe to forward.
 */
class TaskFileUploader
{
    public const MAX_UPLOAD_BYTES = 15 * 1024 * 1024; // matches public/.user.ini's raised cap
    private const URL_TTL         = '+5 minutes';

    /** @var string[] */
    private const ALLOWED_MIME_TYPES = [
        'application/pdf',
        'image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/heic', 'image/heif',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.ms-powerpoint',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'application/vnd.oasis.opendocument.text',
        'application/vnd.oasis.opendocument.spreadsheet',
        'application/vnd.oasis.opendocument.presentation',
        'text/plain', 'text/csv',
        'application/zip',
    ];

    public function __construct(
        private readonly S3Client $s3Client,
        private readonly string $s3Bucket,
    ) {}

    /** Uploads {file} for {task}. Returns the new TaskFile (not yet persisted), or an error message to show. */
    public function upload(Task $task, UploadedFile $file, ?User $uploadedBy): TaskFile|string
    {
        $name = $this->cleanName($file->getClientOriginalName());
        if (!$file->isValid()) {
            return $file->getError() === UPLOAD_ERR_INI_SIZE || $file->getError() === UPLOAD_ERR_FORM_SIZE
                ? sprintf('%s is too large. Files can be up to 15MB.', $name)
                : sprintf('%s didn\'t come through properly. Please try again.', $name);
        }

        return $this->store($task, $name, (string) $file->getMimeType(), (int) $file->getSize(), fopen($file->getPathname(), 'rb'), $uploadedBy);
    }

    /**
     * The same for a file that arrived as bytes, such as an email attachment. Its type is read
     * from the content, not taken from the sender.
     */
    public function uploadContent(Task $task, string $filename, string $content, ?User $uploadedBy): TaskFile|string
    {
        return $this->store($task, $this->cleanName($filename), self::detectMime($content), strlen($content), $content, $uploadedBy);
    }

    public static function isAllowedType(string $mime): bool
    {
        return in_array($mime, self::ALLOWED_MIME_TYPES, true);
    }

    /** The type of a file, read from its content. */
    public static function detectMime(string $content): string
    {
        return (string) ((new \finfo(FILEINFO_MIME_TYPE))->buffer($content) ?: 'application/octet-stream');
    }

    /** @param resource|string $body */
    private function store(Task $task, string $name, string $mime, int $size, mixed $body, ?User $uploadedBy): TaskFile|string
    {
        if ($size > self::MAX_UPLOAD_BYTES) {
            return sprintf('%s is too large. Files can be up to 15MB.', $name);
        }
        if (!self::isAllowedType($mime)) {
            return sprintf('%s isn\'t a type of file that can be attached. Use a PDF, image, Office or OpenDocument file, text, CSV or zip.', $name);
        }

        // The key keeps a plain-ASCII form of the name, for anyone browsing the bucket; the download keeps the real one.
        $keyName = trim(preg_replace('/[^A-Za-z0-9._-]+/', '-', $name) ?? '', '-') ?: 'file';
        $key = sprintf('task-files/%d/%s-%s', $task->getId(), bin2hex(random_bytes(8)), $keyName);
        try {
            $this->s3Client->putObject([
                'Bucket'      => $this->s3Bucket,
                'Key'         => $key,
                'Body'        => $body,
                'ContentType' => $mime,
            ]);
        } catch (S3Exception) {
            return sprintf('Something went wrong uploading %s. Please try again shortly.', $name);
        }

        return new TaskFile($task, $key, $name, $mime, $size, $uploadedBy);
    }

    public function remove(TaskFile $file): void
    {
        try {
            $this->s3Client->deleteObject(['Bucket' => $this->s3Bucket, 'Key' => $file->getS3Key()]);
        } catch (S3Exception) {
            // An orphaned object in S3 is wasted storage, not worth failing the delete over.
        }
    }

    /** A short-lived signed URL for {file}: images and PDFs open in the browser, anything else downloads. */
    public function getDownloadUrl(TaskFile $file): string
    {
        $inline  = $file->isImage() || $file->getMimeType() === 'application/pdf';
        $command = $this->s3Client->getCommand('GetObject', [
            'Bucket'                     => $this->s3Bucket,
            'Key'                        => $file->getS3Key(),
            'ResponseContentDisposition' => ($inline ? 'inline' : 'attachment') . '; filename="' . str_replace(['"', '\\'], '', $file->getOriginalFilename()) . '"',
        ]);

        return (string) $this->s3Client->createPresignedRequest($command, self::URL_TTL)->getUri();
    }

    /** The original name, minus any path and control characters, and kept to a length that fits the S3 key and column. */
    public function cleanName(string $name): string
    {
        $name = trim(preg_replace('/[\x00-\x1F\x7F\/\\\\]+/', '', basename($name)) ?? '');
        if ($name === '') {
            return 'file';
        }
        if (mb_strlen($name) > 150) {
            $ext  = pathinfo($name, PATHINFO_EXTENSION);
            $name = mb_substr(pathinfo($name, PATHINFO_FILENAME), 0, 140) . ($ext !== '' ? '.' . mb_substr($ext, 0, 9) : '');
        }

        return $name;
    }
}
