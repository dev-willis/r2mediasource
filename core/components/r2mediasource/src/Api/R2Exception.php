<?php

namespace R2MediaSource\Api;

use RuntimeException;
use Throwable;

/**
 * Thrown by the PHP API. $reason is stable and meant for code; the message is
 * for people and never contains credentials.
 */
final class R2Exception extends RuntimeException
{
    /** The media source does not exist or is not a Cloudflare R2 source. */
    public const NOT_R2_SOURCE = 'not_r2_source';
    /** The media source's settings are incomplete or invalid. */
    public const CONFIG = 'config';
    /** The path is malformed, escapes the source, or has unsafe characters. */
    public const INVALID_PATH = 'invalid_path';
    /** The extension is not allowed, or a web server could run the file. */
    public const NOT_ALLOWED = 'not_allowed';
    /** The contents do not match the image extension. */
    public const CONTENT_MISMATCH = 'content_mismatch';
    /** No such file. */
    public const NOT_FOUND = 'not_found';
    /** The target exists and overwriting was not asked for. */
    public const EXISTS = 'exists';
    /** Too big to read into memory, or a folder with too many objects. */
    public const TOO_LARGE = 'too_large';
    /** A public URL was asked for on a private source. */
    public const NOT_PUBLIC = 'not_public';
    /** An argument is out of range. */
    public const INVALID_ARGUMENT = 'invalid_argument';
    /** R2 or the network failed; details are in the MODX error log. */
    public const REQUEST_FAILED = 'request_failed';

    public function __construct(public readonly string $reason, string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public function reason(): string
    {
        return $this->reason;
    }
}
