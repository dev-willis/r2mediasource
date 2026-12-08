<?php

namespace R2MediaSource\Api;

/**
 * A folder in an R2 media source. Paths are relative to the source root.
 */
final class FolderInfo
{
    public function __construct(public readonly string $path)
    {
    }

    public function name(): string
    {
        return basename($this->path);
    }

    public function isFile(): bool
    {
        return false;
    }
}
