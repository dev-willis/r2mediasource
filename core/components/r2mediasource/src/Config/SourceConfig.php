<?php

namespace R2MediaSource\Config;

use R2MediaSource\Support\PathGuard;

/**
 * Validated, normalized, immutable settings of one R2 media source.
 *
 * Built once per request from the media source properties. Everything that
 * reaches the S3 client or ends up in a URL goes through here first, so the
 * rest of the code can trust these values.
 *
 * Credentials are deliberately not part of this object (see the credential
 * resolver), so it can be logged or dumped while debugging without leaking them.
 */
final class SourceConfig
{
    public const DEFAULT_LISTING_CACHE_TTL = 60;
    public const MAX_LISTING_CACHE_TTL = 3600;
    /** R2 (like S3) requires multipart parts of at least 5 MiB. */
    public const MIN_MULTIPART_THRESHOLD_MB = 5;
    public const DEFAULT_MULTIPART_THRESHOLD_MB = 50;
    public const DEFAULT_MAX_RENAME_OBJECTS = 1000;
    public const BUCKET_PUBLIC = 'public';
    public const BUCKET_PRIVATE = 'private';
    /** Seconds a presigned URL is valid. R2 allows 1 s to 7 days. */
    public const DEFAULT_SIGNED_URL_TTL = 3600;
    public const MIN_SIGNED_URL_TTL = 60;
    public const MAX_SIGNED_URL_TTL = 604800;
    /** Largest image (MB) a private source shows as a thumbnail; 0 shows none. */
    public const DEFAULT_PRIVATE_THUMB_MAX_MB = 2;
    /** R2's largest object, as R2Adapter::MAX_OBJECT_BYTES: the highest upload_max_mb */
    public const MAX_OBJECT_BYTES = 5 * 1024 * 1024 * 1024 * 1024 - 5 * 1024 * 1024 * 1024;
    public const DEFAULT_ATTACHMENT_EXTENSIONS = 'html,htm,xhtml,shtml,xml,svg,svgz,js,mjs';
    /** S3/R2 object keys are limited to 1024 bytes; keep room for file names. */
    public const MAX_PREFIX_BYTES = 512;

    /**
     * @param list<string> $attachmentExtensions lower-case, without dots
     */
    public function __construct(
        public readonly string $accountId,
        public readonly Jurisdiction $jurisdiction,
        public readonly string $bucket,
        public readonly string $prefix,
        public readonly string $publicUrl,
        public readonly bool $imageTransform,
        public readonly int $listingCacheTtl,
        public readonly int $multipartThresholdBytes,
        public readonly int $maxRenameObjects,
        public readonly array $attachmentExtensions,
        public readonly bool $private = false,
        public readonly int $signedUrlTtl = self::DEFAULT_SIGNED_URL_TTL,
        public readonly int $privateThumbMaxBytes = self::DEFAULT_PRIVATE_THUMB_MAX_MB * 1024 * 1024,
        public readonly bool $snippetAccess = false,
        /** upload_max_mb in bytes; null: the site's upload_maxsize applies */
        public readonly ?int $uploadMaxBytes = null,
    ) {
    }

    /**
     * @param array<string, mixed> $p media source properties as name => value
     *
     * @throws InvalidConfigException
     */
    public static function fromProperties(array $p): self
    {
        $errors = [];

        $accountId = strtolower(trim((string)($p['account_id'] ?? '')));
        if (!preg_match('/^[0-9a-f]{32}$/D', $accountId)) {
            $errors['account_id'] = 'r2mediasource.err_account_id';
        }

        $jurisdiction = Jurisdiction::tryFrom((string)($p['jurisdiction'] ?? 'default'));
        if ($jurisdiction === null) {
            $errors['jurisdiction'] = 'r2mediasource.err_jurisdiction';
        }

        $bucket = trim((string)($p['bucket'] ?? ''));
        if (!self::isValidBucketName($bucket)) {
            $errors['bucket'] = 'r2mediasource.err_bucket';
        }

        $prefix = self::normalizePrefix((string)($p['prefix'] ?? ''));
        if ($prefix === null) {
            $errors['prefix'] = 'r2mediasource.err_prefix';
        }

        $access = strtolower(trim((string)($p['bucket_access'] ?? self::BUCKET_PUBLIC)));
        if (!in_array($access, [self::BUCKET_PUBLIC, self::BUCKET_PRIVATE], true)) {
            $errors['bucket_access'] = 'r2mediasource.err_bucket_access';
        }
        $private = $access === self::BUCKET_PRIVATE;

        $imageTransform = self::toBool($p['image_transform'] ?? false);
        if ($private) {
            // A private source has no public URL; one filled in would suggest
            // the files are public. Transformations need a public URL.
            $publicUrl = '';
            if (trim((string)($p['public_url'] ?? '')) !== '') {
                $errors['public_url'] = 'r2mediasource.err_public_url_private';
            }
            if ($imageTransform) {
                $errors['image_transform'] = 'r2mediasource.err_image_transform_private';
            }
        } else {
            $publicUrl = self::normalizePublicUrl((string)($p['public_url'] ?? ''));
            if ($publicUrl === null) {
                $errors['public_url'] = 'r2mediasource.err_public_url';
            }
            if ($imageTransform && $publicUrl !== null && self::isR2DevUrl($publicUrl)) {
                // Image Transformations run on a Cloudflare zone; r2.dev is not one.
                $errors['image_transform'] = 'r2mediasource.err_image_transform_r2dev';
            }
        }

        $signedTtl = self::toInt($p['signed_url_ttl'] ?? self::DEFAULT_SIGNED_URL_TTL);
        if ($signedTtl === null || $signedTtl < self::MIN_SIGNED_URL_TTL || $signedTtl > self::MAX_SIGNED_URL_TTL) {
            $errors['signed_url_ttl'] = 'r2mediasource.err_signed_url_ttl';
        }

        $thumbMax = self::toInt($p['private_thumb_max_mb'] ?? self::DEFAULT_PRIVATE_THUMB_MAX_MB);
        if ($thumbMax === null || $thumbMax < 0 || $thumbMax > 1024) {
            $errors['private_thumb_max_mb'] = 'r2mediasource.err_private_thumb_max_mb';
        }

        // Megabytes, decimals allowed (0.5 = 512 KB); empty: the site's
        // upload_maxsize. Up to R2's largest object.
        $uploadMax = null;
        $uploadMaxMb = trim((string)($p['upload_max_mb'] ?? ''));
        if ($uploadMaxMb !== '') {
            $bytes = preg_match('/^\d{1,7}(\.\d{1,6})?$/D', $uploadMaxMb) ? (int)round((float)$uploadMaxMb * 1024 * 1024) : 0;
            if ($bytes < 1 || $bytes > self::MAX_OBJECT_BYTES) {
                $errors['upload_max_mb'] = 'r2mediasource.err_upload_max_mb';
            } else {
                $uploadMax = $bytes;
            }
        }

        $ttl = self::toInt($p['listing_cache_ttl'] ?? self::DEFAULT_LISTING_CACHE_TTL);
        if ($ttl === null || $ttl < 0 || $ttl > self::MAX_LISTING_CACHE_TTL) {
            $errors['listing_cache_ttl'] = 'r2mediasource.err_listing_cache_ttl';
        }

        $threshold = self::toInt($p['multipart_threshold'] ?? self::DEFAULT_MULTIPART_THRESHOLD_MB);
        if ($threshold === null || $threshold < self::MIN_MULTIPART_THRESHOLD_MB) {
            $errors['multipart_threshold'] = 'r2mediasource.err_multipart_threshold';
        }

        $maxRename = self::toInt($p['max_rename_objects'] ?? self::DEFAULT_MAX_RENAME_OBJECTS);
        if ($maxRename === null || $maxRename < 1) {
            $errors['max_rename_objects'] = 'r2mediasource.err_max_rename_objects';
        }

        if ($errors) {
            throw new InvalidConfigException($errors);
        }

        return new self(
            accountId: $accountId,
            jurisdiction: $jurisdiction,
            bucket: $bucket,
            prefix: $prefix,
            publicUrl: $publicUrl,
            imageTransform: $imageTransform,
            listingCacheTtl: $ttl,
            multipartThresholdBytes: $threshold * 1024 * 1024,
            maxRenameObjects: $maxRename,
            attachmentExtensions: self::toExtensionList(
                (string)($p['attachment_extensions'] ?? self::DEFAULT_ATTACHMENT_EXTENSIONS)
            ),
            private: $private,
            signedUrlTtl: $signedTtl,
            privateThumbMaxBytes: $thumbMax * 1024 * 1024,
            snippetAccess: self::toBool($p['snippet_access'] ?? false),
            uploadMaxBytes: $uploadMax,
        );
    }

    public function endpoint(): string
    {
        return $this->jurisdiction->endpoint($this->accountId);
    }

    /**
     * A Cloudflare Image Transformations URL for an object, resized to fit
     * within $width x $height (never enlarged), in the best format the browser
     * accepts. The options are built here from integers only.
     *
     * @param string $path object path relative to the media source root
     */
    public function transformUrl(string $path, int $width, int $height): string
    {
        $parts = parse_url($this->publicUrl);
        $origin = 'https://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $options = 'width=' . max(1, $width) . ',height=' . max(1, $height) . ',fit=scale-down,format=auto';
        $source = ltrim($parts['path'] ?? '/', '/') . PathGuard::encodeForUrl($this->prefix . $path);

        return $origin . '/cdn-cgi/image/' . $options . '/' . $source;
    }

    public static function isR2DevUrl(string $url): bool
    {
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));

        return $host === 'r2.dev' || str_ends_with($host, '.r2.dev');
    }

    /**
     * R2 bucket names: 3-63 characters, lower-case letters, digits and
     * hyphens, starting and ending with a letter or digit.
     */
    public static function isValidBucketName(string $bucket): bool
    {
        return (bool)preg_match('/^[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$/D', $bucket);
    }

    /**
     * Normalizes a key prefix to '' or 'segment/segment/'.
     *
     * Returns null for anything that could escape or confuse the prefix:
     * '.' or '..' segments, backslashes, control characters, invalid UTF-8,
     * or an over-long value.
     */
    public static function normalizePrefix(string $prefix): ?string
    {
        $prefix = trim($prefix);
        if ($prefix === '') {
            return '';
        }
        if (!preg_match('//u', $prefix)
            || preg_match('/[\x00-\x1F\x7F\\\\]/', $prefix)
            || strlen($prefix) > self::MAX_PREFIX_BYTES
        ) {
            return null;
        }

        $segments = array_values(array_filter(explode('/', $prefix), static fn ($s) => $s !== ''));
        foreach ($segments as $segment) {
            if ($segment === '.' || $segment === '..' || trim($segment) !== $segment) {
                return null;
            }
        }

        return $segments ? implode('/', $segments) . '/' : '';
    }

    /**
     * Accepts only an absolute https URL with a host and an optional path:
     * no credentials, query string or fragment. Returns it with a trailing slash.
     */
    public static function normalizePublicUrl(string $url): ?string
    {
        $url = trim($url);
        if ($url === '' || preg_match('/[\x00-\x20\x7F\\\\]/', $url)) {
            return null;
        }

        $parts = parse_url($url);
        if ($parts === false
            || strtolower($parts['scheme'] ?? '') !== 'https'
            || empty($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
            || str_contains($url, '?')
            || str_contains($url, '#')
        ) {
            return null;
        }

        $host = strtolower($parts['host']);
        if (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || !str_contains($host, '.')) {
            return null;
        }

        $path = $parts['path'] ?? '';
        foreach (explode('/', $path) as $segment) {
            if ($segment === '.' || $segment === '..') {
                return null;
            }
        }

        $port = isset($parts['port']) ? ':' . $parts['port'] : '';

        return 'https://' . $host . $port . '/' . ltrim(rtrim($path, '/') . '/', '/');
    }

    /**
     * @return list<string>
     */
    private static function toExtensionList(string $value): array
    {
        $list = [];
        foreach (explode(',', strtolower($value)) as $ext) {
            $ext = ltrim(trim($ext), '.');
            if ($ext !== '' && preg_match('/^[a-z0-9]+$/D', $ext)) {
                $list[$ext] = $ext;
            }
        }

        return array_values($list);
    }

    private static function toInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^\s*\d+\s*$/D', $value)) {
            return (int)$value;
        }

        return null;
    }

    private static function toBool(mixed $value): bool
    {
        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
        }

        return (bool)$value;
    }
}
