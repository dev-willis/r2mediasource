<?php

namespace R2MediaSource\Api;

/**
 * A file in an R2 media source. Paths are relative to the source root.
 */
final class FileInfo
{
    public function __construct(
        public readonly string $path,
        public readonly int $size,
        /** Unix time, or null if R2 did not say. */
        public readonly ?int $lastModified,
        /** Lower-case extension without the dot; '' if none. */
        public readonly string $extension,
        /** From a HEAD request (info()), or from the extension (listings). */
        public readonly string $mimeType,
    ) {
    }

    public function name(): string
    {
        return basename($this->path);
    }

    public function isFile(): bool
    {
        return true;
    }
}
