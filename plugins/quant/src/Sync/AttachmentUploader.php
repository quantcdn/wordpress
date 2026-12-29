<?php

declare(strict_types=1);

namespace Quant\Sync;

use Quant\Api\ContentApiInterface;
use RuntimeException;

/**
 * Uploads the local files the Content API reports as attachments of a page.
 *
 * The API scans published markup for scripts, stylesheets and media and
 * returns their paths with the md5 it already holds. Files that exist on
 * disk and differ are uploaded, so plugin and core assets reach the edge
 * without being theme assets or media library items. A file whose address is
 * not a path on disk, because the web server maps it, is fetched instead.
 */
class AttachmentUploader
{
    /** Option that keeps the md5 of uploaded inline-referenced files. */
    public const INLINE_OPTION = 'quant_inline_asset_md5';

    /** @var array<string, string> path => md5 uploaded in this process */
    private array $uploaded = [];

    /** @var array<string, true> Paths that were fetched in this process */
    private array $fetched = [];

    public function __construct(
        private readonly ContentApiInterface $api,
        private readonly InternalFetcher $fetcher
    ) {
    }

    /**
     * @param array<string, mixed> $attachments The `attachments` member of a publish response
     * @return array{uploaded: int, skipped: int, errors: array<string>}
     */
    public function upload(array $attachments): array
    {
        $summary = ['uploaded' => 0, 'skipped' => 0, 'errors' => []];

        foreach ($this->flatten($attachments) as $item) {
            $outcome = $this->uploadOne($item);
            if ($outcome === true) {
                $summary['uploaded']++;
            } elseif ($outcome === false) {
                $summary['skipped']++;
            } else {
                $summary['errors'][] = $outcome;
            }
        }

        return $summary;
    }

    /**
     * Uploads the site icons, and the local scripts and stylesheets that a page
     * names only inside inline JSON, such as the WordPress emoji loader
     * ("concatemoji"). The Content API does not report these. The md5 of each upload is kept, so
     * a file is sent again only when it changes.
     *
     * @return array{uploaded: int, skipped: int, errors: array<string>}
     */
    public function uploadInlineReferences(string $markup): array
    {
        $known = get_option(self::INLINE_OPTION, []);
        $known = is_array($known) ? $known : [];
        $paths = array_merge(self::inlineReferences($markup), self::iconReferences($markup));
        $items = array_map(static fn(string $path): array => ['path' => $path, 'existing_md5' => $known[$path] ?? null], $paths);

        $summary = $this->upload(['js' => $items]);

        $changed = array_diff_assoc(array_intersect_key($this->uploaded, array_flip($paths)), $known);
        if ($changed !== []) {
            update_option(self::INLINE_OPTION, array_merge($known, $changed), false);
        }

        return $summary;
    }

    /**
     * Root-relative /wp-includes/ and /wp-content/ .js and .css paths in JSON
     * strings, with "\/" unescaped and the query string removed.
     *
     * @return array<int, string>
     */
    public static function inlineReferences(string $markup): array
    {
        // A JSON value: the string follows ":", "," or "[", never an HTML attribute.
        $pattern = '#[:,\[]\s*"((?:\\\\?/)(?:wp-includes|wp-content)(?:\\\\?/)[^"\s<>?]+?\.(?:js|css))(?:\?[^"]*)?"#';
        if (!preg_match_all($pattern, $markup, $matches)) {
            return [];
        }

        return array_values(array_unique(array_map(static fn(string $path): string => str_replace('\\/', '/', $path), $matches[1])));
    }

    /**
     * Root-relative paths of the site icons: `<link rel="icon">` and its variants, and the Windows tile image.
     *
     * @return array<int, string>
     */
    public static function iconReferences(string $markup): array
    {
        $tags = '#<link\b[^>]*\brel=["\'](?:shortcut icon|icon|apple-touch-icon(?:-precomposed)?)["\'][^>]*>|<meta\b[^>]*\bname=["\']msapplication-TileImage["\'][^>]*>#i';
        preg_match_all($tags, $markup, $found);

        $paths = [];
        foreach ($found[0] as $tag) {
            if (preg_match('#\b(?:href|content)=["\']([^"\']+)["\']#i', $tag, $url) !== 1 || !Paths::isLocal($url[1])) {
                continue;
            }
            $path = wp_parse_url($url[1], PHP_URL_PATH);
            if (is_string($path)) {
                $paths[$path] = $path;
            }
        }

        return array_values($paths);
    }

    /**
     * @param array<string, mixed> $attachments
     * @return array<int, array<string, mixed>>
     */
    public function flatten(array $attachments): array
    {
        $media = is_array($attachments['media'] ?? null) ? $attachments['media'] : [];

        $groups = [
            $attachments['js'] ?? [],
            $attachments['css'] ?? [],
            $media['images'] ?? [],
            $media['documents'] ?? [],
            $media['video'] ?? [],
            $media['audio'] ?? [],
            $attachments['fonts'] ?? [],
        ];

        $items = [];
        foreach ($groups as $group) {
            if (!is_array($group)) {
                continue;
            }
            foreach ($group as $item) {
                if (is_array($item) && isset($item['path'])) {
                    $items[] = $item;
                }
            }
        }

        return $items;
    }

    /**
     * @param array<string, mixed> $item
     * @return bool|string true uploaded, false skipped, string error
     */
    private function uploadOne(array $item): bool|string
    {
        $url = $this->servableUrl($item);
        if ($url === null) {
            return false;
        }

        $servedPath = Paths::normalise(strtok($url, '?') ?: $url);
        $file = Paths::localFile($url);
        $contents = $file === null ? $this->fetchMapped($servedPath) : null;
        $md5 = $file !== null ? md5_file($file) : self::hash($contents);
        $known = [$item['existing_md5'] ?? null, $this->uploaded[$servedPath] ?? null];
        if ($md5 === false || in_array($md5, $known, true)) {
            return false;
        }

        return $this->send($servedPath, $md5, $file, (string) $contents);
    }

    /**
     * @return bool|string true uploaded, false skipped, string error
     */
    private function send(string $servedPath, string $md5, ?string $file, string $contents): bool|string
    {
        $response = $file !== null
            ? $this->api->uploadFile($servedPath, $file)
            : $this->api->uploadContents($servedPath, $contents);
        if (!$response->success) {
            return "{$servedPath}: {$response->message}";
        }
        if (!empty($response->data[VisitorAccess::SKIPPED])) {
            return false;
        }

        $this->uploaded[$servedPath] = $md5;

        return true;
    }

    private static function hash(?string $contents): string|false
    {
        return $contents === null ? false : md5($contents);
    }

    /**
     * Contents of a public file that the web server maps to another location, or null. One request per path and process.
     */
    private function fetchMapped(string $path): ?string
    {
        if (isset($this->fetched[$path]) || str_contains($path, '..') || !Paths::isPublicFileName($path)) {
            return null;
        }
        $this->fetched[$path] = true;

        try {
            $result = $this->fetcher->fetch($path);
        } catch (RuntimeException) {
            return null;
        }

        return $result->isOk() && !str_contains($result->contentType, 'text/html') ? $result->body : null;
    }

    /**
     * The local, root-relative URL of an attachment, or null when Quant cannot serve it from this site.
     *
     * @param array<string, mixed> $item
     */
    private function servableUrl(array $item): ?string
    {
        $original = (string) ($item['original_path'] ?? $item['path']);
        if (!Paths::isLocal($original)) {
            return null;
        }

        $url = urldecode((string) $item['path']);
        if ($url === '/css' || !str_starts_with($url, '/') || str_starts_with($url, '//')) {
            return null;
        }

        return $url;
    }
}
