<?php

namespace R2MediaSource\Support;

use Throwable;
use xPDO\xPDO;

/**
 * Folder listings kept in MODX's cache between requests, for one bucket.
 *
 * Every write to the bucket through any R2 media source replaces the bucket's
 * generation token, and every listing key includes it, so all listings of the
 * bucket are stale at once. Working out exactly which folders a write touched
 * (a folder rename touches every folder below it, and two sources can share a
 * bucket with overlapping prefixes) would be easy to get wrong; writes are rare
 * next to reads. Stale entries simply expire.
 *
 * Writes by other tools are not seen: they show up when the TTL runs out, or
 * after Clear Cache, which empties the "default" partition used here.
 *
 * Only names, sizes and dates are stored: no credentials, nothing that depends
 * on the user. A broken or missing cache only costs requests.
 */
final class ListingCache
{
    private const OPTIONS = [xPDO::OPT_CACHE_KEY => 'default'];
    private const KEY_PREFIX = 'r2mediasource/';

    private readonly string $scope;

    /**
     * @param string $scope identifies the bucket: endpoint and bucket name
     * @param int $ttl seconds a listing is kept; 0 never stores or reads one,
     *        but writes still invalidate listings cached by other sources
     */
    public function __construct(private readonly xPDO $xpdo, string $scope, private readonly int $ttl)
    {
        $this->scope = hash('sha256', $scope);
    }

    /**
     * @return array<mixed>|null the stored listing of a key prefix, or null
     */
    public function get(string $prefix): ?array
    {
        if ($this->ttl <= 0) {
            return null;
        }
        try {
            $value = $this->xpdo->getCacheManager()?->get($this->listKey($prefix), self::OPTIONS);
        } catch (Throwable) {
            return null;
        }

        return is_array($value) ? $value : null;
    }

    /**
     * @param array<mixed> $listing
     */
    public function put(string $prefix, array $listing): void
    {
        if ($this->ttl <= 0) {
            return;
        }
        try {
            $this->xpdo->getCacheManager()?->set($this->listKey($prefix), $listing, $this->ttl, self::OPTIONS);
        } catch (Throwable) {
            // Only a lost optimisation.
        }
    }

    /**
     * Makes every cached listing of this bucket stale.
     */
    public function invalidate(): void
    {
        try {
            $this->xpdo->getCacheManager()?->set($this->generationKey(), bin2hex(random_bytes(8)), 0, self::OPTIONS);
        } catch (Throwable) {
            // Listings then live until their TTL; nothing else to do.
        }
    }

    private function listKey(string $prefix): string
    {
        return self::KEY_PREFIX . 'list-' . hash('sha256', $this->scope . "\0" . $this->generation() . "\0" . $prefix);
    }

    private function generationKey(): string
    {
        return self::KEY_PREFIX . 'gen-' . $this->scope;
    }

    private function generation(): string
    {
        $cache = $this->xpdo->getCacheManager();
        $generation = $cache?->get($this->generationKey(), self::OPTIONS);
        if (!is_string($generation) || $generation === '') {
            // Missing (first use, or after Clear Cache): start a new one, so
            // nothing stored under an older token can ever be read again.
            $generation = bin2hex(random_bytes(8));
            $cache?->set($this->generationKey(), $generation, 0, self::OPTIONS);
        }

        return $generation;
    }
}
