<?php

namespace R2MediaSource\Flysystem;

use League\Flysystem\FilesystemException;
use RuntimeException;

/**
 * A folder operation was refused before anything changed, because the folder
 * holds more objects than the media source's limit.
 */
final class TooManyObjects extends RuntimeException implements FilesystemException
{
    public function __construct(public readonly int $limit)
    {
        parent::__construct("The folder holds more than {$limit} objects.");
    }
}
