<?php

namespace R2MediaSource\Support;

use InvalidArgumentException;

/**
 * Checks and normalizes object paths coming from manager requests and from
 * bucket listings.
 *
 * Paths here are relative to the media source root (the configured prefix is
 * added by the adapter). Flysystem also normalizes paths, but this runs first
 * and is stricter, so nothing malformed reaches the S3 client or a URL.
 */
final class PathGuard
{
    /** S3/R2 keys are at most 1024 bytes, prefix included. */
    public const MAX_KEY_BYTES = 1024;

    /**
     * Characters the MODX manager cannot display safely: core templates put
     * file names into HTML and into single-quoted JavaScript in onclick
     * attributes, escaping only some of these.
     */
    private const DISPLAY_UNSAFE = '/[\'"<>`\\\\]/';

    /**
     * Returns '' for the root, otherwise 'a/b/c' (no leading or trailing slash).
     *
     * @throws InvalidArgumentException for '.'/'..' segments, backslashes,
     *         control or format characters, invalid UTF-8 or an over-long path
     */
    public static function normalize(string $path): string
    {
        if ($path === '' || $path === '/') {
            return '';
        }
        if (!preg_match('//u', $path)) {
            throw new InvalidArgumentException('Path is not valid UTF-8.');
        }
        if (str_contains($path, '\\') || preg_match('/\p{C}/u', $path)) {
            throw new InvalidArgumentException('Path contains a backslash or control character.');
        }
        if (strlen($path) > self::MAX_KEY_BYTES) {
            throw new InvalidArgumentException('Path is too long.');
        }

        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '') {
                continue;
            }
            if ($segment === '.' || $segment === '..') {
                throw new InvalidArgumentException('Path contains a relative segment.');
            }
            $segments[] = $segment;
        }

        return implode('/', $segments);
    }

    /**
     * Like normalize(), but returns null instead of throwing.
     */
    public static function tryNormalize(string $path): ?string
    {
        try {
            return self::normalize($path);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Whether a file or folder name can be shown in the manager without
     * risking script injection through core templates.
     */
    public static function isDisplaySafe(string $name): bool
    {
        return $name !== '' && !preg_match(self::DISPLAY_UNSAFE, $name) && !preg_match('/\p{C}/u', $name);
    }

    /**
     * Encodes a key for use in a URL path: each segment is percent-encoded,
     * slashes are kept.
     */
    public static function encodeForUrl(string $key): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $key)));
    }
}
