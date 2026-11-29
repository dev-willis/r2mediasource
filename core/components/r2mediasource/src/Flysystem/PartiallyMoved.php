<?php

namespace R2MediaSource\Flysystem;

use League\Flysystem\FilesystemException;
use RuntimeException;

/**
 * A folder was copied completely to its new place, but some originals could
 * not be deleted: both folders now exist. Nothing was lost.
 */
final class PartiallyMoved extends RuntimeException implements FilesystemException
{
}
