<?php

declare(strict_types=1);

namespace Quant\Sync;

use Quant\Api\ApiResponse;
use Quant\Api\FileGuardInterface;
use RuntimeException;

/**
 * Keeps files of the uploads folder that a visitor cannot open out of Quant.
 *
 * Form and access control plugins keep private documents in the uploads
 * folder and protect them with web server rules or a login. The plugin reads
 * from disk, where those rules do not apply. So it first asks the web server
 * for the file, as a visitor does, and uploads it only when it is served.
 */
final class VisitorAccess implements FileGuardInterface
{
    /** `data` member of the response for a file that is not uploaded. */
    public const SKIPPED = 'skipped';

    /** 416: the file is served, but it is empty. */
    private const SERVED = [200, 206, 416];
    private const TRY_LATER = [408, 425, 429];

    public function __construct(
        private readonly InternalFetcher $fetcher
    ) {
    }

    public function refuse(string $path, string $localPath): ?ApiResponse
    {
        if (!self::isUpload($localPath)) {
            return null;
        }

        try {
            $result = $this->fetcher->fetchAsVisitor(self::encode($path));
        } catch (RuntimeException $error) {
            return self::failure($error->getMessage());
        }

        if ($result->status < 100 || $result->status >= 500 || in_array($result->status, self::TRY_LATER, true)) {
            return self::failure("HTTP {$result->status}");
        }

        $served = in_array($result->status, self::SERVED, true) && !self::isPageInsteadOfFile($path, $result->contentType);

        /**
         * Filters whether a file of the uploads folder may be uploaded to Quant.
         *
         * @param bool   $served True when the web server gives the file to a visitor.
         * @param string $path   Root-relative URL path of the file.
         * @param int    $status HTTP status of the visitor request.
         */
        if ((bool) apply_filters('quant_visitor_can_open_file', $served, $path, $result->status)) {
            return null;
        }

        return ApiResponse::success([self::SKIPPED => true], "Not uploaded: visitors cannot open this file (HTTP {$result->status})");
    }

    private static function failure(string $detail): ApiResponse
    {
        return ApiResponse::error('Could not check whether visitors can open this file', 503, [], $detail, true);
    }

    private static function isUpload(string $localPath): bool
    {
        $uploads = wp_get_upload_dir();
        $base = is_string($uploads['basedir'] ?? null) ? $uploads['basedir'] : '';
        if ($base === '') {
            return false;
        }

        // Both forms: the folder, or a file in it, can be a symbolic link.
        return self::isInside($localPath, $base)
            || self::isInside((string) realpath($localPath), (string) realpath($base));
    }

    private static function isInside(string $file, string $folder): bool
    {
        return $folder !== '' && str_starts_with($file, rtrim($folder, '/') . '/');
    }

    /** A login or error page that is sent with status 200. */
    private static function isPageInsteadOfFile(string $path, string $contentType): bool
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return str_contains(strtolower($contentType), 'text/html') && !in_array($extension, ['html', 'htm'], true);
    }

    private static function encode(string $path): string
    {
        return implode('/', array_map(static fn(string $part): string => rawurlencode(rawurldecode($part)), explode('/', $path)));
    }
}
