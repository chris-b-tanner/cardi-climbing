<?php

namespace App\Service;

use App\Entity\Product;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Resizes/re-encodes an admin-uploaded product photo and stores it in S3, under the `products/`
 * prefix. Served as a plain public URL, not a signed one — shown on the public shop and POS tiles,
 * so it needs to be publicly fetchable. Relies on a bucket policy granting public GetObject on
 * `products/*` — not an object-level ACL, since newer S3 buckets have "Object Ownership: Bucket
 * owner enforced" by default, which rejects ACL params outright. Same pattern as AvatarUploader.
 */
class ProductImageUploader
{
    private const MAX_UPLOAD_BYTES = 5 * 1024 * 1024; // 5MB raw upload — matches public/.user.ini's raised cap
    private const DIMENSION        = 640;              // stored/served square size, in pixels
    private const JPEG_QUALITY     = 85;

    /** @var string[] */
    private const ALLOWED_MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    public function __construct(
        private readonly S3Client $s3Client,
        private readonly string $s3Bucket,
    ) {}

    /**
     * Validates, resizes, and uploads {file} as {product}'s new photo, deleting whichever one it
     * had before. Returns an error message to show the admin, or null on success.
     */
    public function upload(Product $product, UploadedFile $file, bool $deleteOldObject = true): ?string
    {
        if (!$file->isValid()) {
            return 'That upload didn\'t come through properly — please try again.';
        }

        if ($file->getSize() > self::MAX_UPLOAD_BYTES) {
            return 'That image is too large — please choose one under 5MB.';
        }

        if (!in_array($file->getMimeType(), self::ALLOWED_MIME_TYPES, true)) {
            return 'Please upload a JPEG, PNG, WebP, or GIF image.';
        }

        $contents = file_get_contents($file->getPathname());
        $source   = $contents !== false ? @imagecreatefromstring($contents) : false;

        if (!$source instanceof \GdImage) {
            return 'That doesn\'t look like a valid image — please try a different file.';
        }

        $resized = $this->resizeToSquare($source);
        imagedestroy($source);

        ob_start();
        imagejpeg($resized, null, self::JPEG_QUALITY);
        $jpegData = ob_get_clean();
        imagedestroy($resized);

        $oldKey = $product->getImageS3Key();
        $newKey = sprintf('products/%d-%s.jpg', $product->getId(), bin2hex(random_bytes(8)));

        try {
            $this->s3Client->putObject([
                'Bucket'       => $this->s3Bucket,
                'Key'          => $newKey,
                'Body'         => $jpegData,
                'ContentType'  => 'image/jpeg',
                // Safe to cache aggressively — every upload gets a fresh random key, so there's
                // never a stale-cache problem to worry about.
                'CacheControl' => 'public, max-age=31536000, immutable',
            ]);
        } catch (S3Exception) {
            return 'Something went wrong uploading that photo — please try again shortly.';
        }

        $product->setImageS3Key($newKey);

        if ($oldKey !== null && $deleteOldObject) {
            try {
                $this->s3Client->deleteObject(['Bucket' => $this->s3Bucket, 'Key' => $oldKey]);
            } catch (S3Exception) {
                // The new photo is already live — an orphaned old object in S3 is wasted storage,
                // not worth failing the whole request over.
            }
        }

        return null;
    }

    /** $deleteObject false just clears the reference, leaving the S3 object for other products that share it. */
    public function remove(Product $product, bool $deleteObject = true): void
    {
        $key = $product->getImageS3Key();
        if ($key === null) {
            return;
        }

        if ($deleteObject) {
            try {
                $this->s3Client->deleteObject(['Bucket' => $this->s3Bucket, 'Key' => $key]);
            } catch (S3Exception) {
                // Same reasoning as above — don't block clearing the reference over a delete failure.
            }
        }

        $product->setImageS3Key(null);
    }

    public function getUrl(Product $product): ?string
    {
        $key = $product->getImageS3Key();
        return $key !== null ? $this->s3Client->getObjectUrl($this->s3Bucket, $key) : null;
    }

    /** Resizes so the shorter side is DIMENSION, then centre-crops to a DIMENSION×DIMENSION square. */
    private function resizeToSquare(\GdImage $source): \GdImage
    {
        $width  = imagesx($source);
        $height = imagesy($source);
        $scale  = self::DIMENSION / min($width, $height);

        $scaledWidth  = max((int) round($width * $scale), self::DIMENSION);
        $scaledHeight = max((int) round($height * $scale), self::DIMENSION);

        $scaled = imagecreatetruecolor($scaledWidth, $scaledHeight);
        imagecopyresampled($scaled, $source, 0, 0, 0, 0, $scaledWidth, $scaledHeight, $width, $height);

        $cropX = (int) round(($scaledWidth - self::DIMENSION) / 2);
        $cropY = (int) round(($scaledHeight - self::DIMENSION) / 2);

        $square = imagecreatetruecolor(self::DIMENSION, self::DIMENSION);
        // Flatten transparency (from a PNG/GIF/WebP source with alpha) onto white — the
        // stored/served format is always JPEG, which has no alpha channel of its own.
        $white = imagecolorallocate($square, 255, 255, 255);
        imagefill($square, 0, 0, $white);
        imagecopy($square, $scaled, 0, 0, $cropX, $cropY, self::DIMENSION, self::DIMENSION);
        imagedestroy($scaled);

        return $square;
    }
}
