<?php

declare(strict_types=1);

namespace Quant\Api;

/**
 * Decides whether a file on disk may be uploaded.
 */
interface FileGuardInterface
{
    /**
     * Null when the file may be uploaded, or the response to return in place of the upload.
     */
    public function refuse(string $path, string $localPath): ?ApiResponse;
}
