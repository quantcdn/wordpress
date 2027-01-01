<?php

declare(strict_types=1);

namespace Quant\Sync;

use Quant\Api\ContentApiInterface;
use WP_Post;

/**
 * Syncs WordPress media library attachments to QuantCDN.
 */
final class MediaSync
{
    public function __construct(
        private readonly ContentApiInterface $api
    ) {
    }

    /**
     * Sync a single attachment to QuantCDN.
     */
    public function sync(int $attachmentId): FileSyncResult
    {
        $post = get_post($attachmentId);

        if (!$post instanceof WP_Post) {
            // Deleted after it was queued: nothing to upload.
            return FileSyncResult::success('', [VisitorAccess::SKIPPED => true]);
        }

        if ($post->post_type !== 'attachment') {
            return FileSyncResult::failure('', "Post {$attachmentId} is not an attachment");
        }

        $localPath = get_attached_file($attachmentId);
        if (!$localPath || !file_exists($localPath)) {
            return $this->missingFile($attachmentId);
        }

        $cdnPath = $this->getAttachmentPath($attachmentId);
        if ($cdnPath === null) {
            return FileSyncResult::failure('', "Could not determine CDN path for attachment {$attachmentId}");
        }

        $result = $this->uploadMain($cdnPath, $localPath);
        if (!$result->success || $result->meta !== [] || !$this->isImage($post)) {
            return $result;
        }

        $sizesSynced = $this->syncImageSizes($attachmentId, $localPath);

        return FileSyncResult::success($cdnPath, array_filter(['sizes_synced' => $sizesSynced]));
    }

    /**
     * The media library can list a file that is no longer on disk. Visitors get
     * a 404 for it and a retry cannot help, so it is skipped. When the whole
     * uploads folder is missing (a storage failure), it is an error.
     */
    private function missingFile(int $attachmentId): FileSyncResult
    {
        $uploads = wp_upload_dir(null, false);
        if (!is_dir((string) ($uploads['basedir'] ?? ''))) {
            return FileSyncResult::failure('', "File not found for attachment {$attachmentId}: the uploads folder is not available");
        }

        return FileSyncResult::success('', [VisitorAccess::SKIPPED => true]);
    }

    /**
     * Upload the original file. The result has the `skipped` meta when visitors
     * cannot open the file; the smaller sizes are then not uploaded either.
     */
    private function uploadMain(string $cdnPath, string $localPath): FileSyncResult
    {
        $response = $this->api->uploadFile($cdnPath, $localPath);
        if (!$response->success) {
            return FileSyncResult::failure($cdnPath, $response->message, $response->detail, $response->transient);
        }

        $skipped = !empty($response->data[VisitorAccess::SKIPPED]);

        return FileSyncResult::success($cdnPath, $skipped ? [VisitorAccess::SKIPPED => true] : []);
    }

    /**
     * Get the CDN path for an attachment.
     */
    public function getAttachmentPath(int $attachmentId): ?string
    {
        $url = wp_get_attachment_url($attachmentId);

        if (!$url) {
            return null;
        }

        $parsed = wp_parse_url($url);
        $path = $parsed['path'] ?? '';

        return $path ?: null;
    }

    /**
     * Check if an attachment is an image.
     */
    private function isImage(WP_Post $post): bool
    {
        return str_starts_with($post->post_mime_type, 'image/');
    }

    /**
     * Sync all generated image sizes for an attachment.
     *
     * @return int Number of sizes successfully synced
     */
    private function syncImageSizes(int $attachmentId, string $mainFilePath): int
    {
        $metadata = wp_get_attachment_metadata($attachmentId);

        if (empty($metadata['sizes']) || !is_array($metadata['sizes'])) {
            return 0;
        }

        $attachmentPath = $this->getAttachmentPath($attachmentId);
        if ($attachmentPath === null) {
            return 0;
        }

        $baseDir = trailingslashit(dirname($mainFilePath));
        $baseUrl = dirname($attachmentPath);
        $sizesSynced = 0;

        foreach ($metadata['sizes'] as $size => $sizeData) {
            if (empty($sizeData['file'])) {
                continue;
            }

            $sizeFilePath = $baseDir . $sizeData['file'];
            $sizeCdnPath = $baseUrl . '/' . $sizeData['file'];

            if (!file_exists($sizeFilePath)) {
                continue;
            }

            $response = $this->api->uploadFile($sizeCdnPath, $sizeFilePath);
            if ($response->success) {
                $sizesSynced++;
            }
        }

        return $sizesSynced;
    }
}
