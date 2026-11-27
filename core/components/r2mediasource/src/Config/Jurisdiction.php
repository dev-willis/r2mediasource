<?php

namespace R2MediaSource\Config;

/**
 * R2 data-location jurisdictions. Each has its own S3 API endpoint host.
 *
 * @see https://developers.cloudflare.com/r2/reference/data-location/
 */
enum Jurisdiction: string
{
    case Default = 'default';
    case EU = 'eu';
    case FedRAMP = 'fedramp';

    /**
     * The S3 API endpoint for a bucket in this jurisdiction.
     */
    public function endpoint(string $accountId): string
    {
        return match ($this) {
            self::Default => "https://{$accountId}.r2.cloudflarestorage.com",
            self::EU => "https://{$accountId}.eu.r2.cloudflarestorage.com",
            self::FedRAMP => "https://{$accountId}.fedramp.r2.cloudflarestorage.com",
        };
    }
}
