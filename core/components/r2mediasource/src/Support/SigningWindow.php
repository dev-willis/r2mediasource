<?php

namespace R2MediaSource\Support;

/**
 * Start times for presigned URLs that stay the same for a while.
 *
 * A presigned URL changes with the time it is signed at, so a browser would
 * download a thumbnail again on every folder view. Signing at the start of a
 * window instead (half the lifetime long) gives the same URL to every request
 * in that window, and every URL handed out is still valid for at least half
 * its lifetime.
 */
final class SigningWindow
{
    /**
     * @return array{start: int, expires: int, maxAge: int} Unix times, and the
     *         seconds a browser may cache the response (constant per window,
     *         as it is part of the signature)
     */
    public static function for(int $now, int $ttl): array
    {
        $step = max(1, intdiv($ttl, 2));
        $start = intdiv($now, $step) * $step;

        return ['start' => $start, 'expires' => $start + $ttl, 'maxAge' => $ttl - $step];
    }
}
