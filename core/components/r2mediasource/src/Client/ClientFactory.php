<?php

namespace R2MediaSource\Client;

use Aws\Credentials\Credentials as AwsCredentials;
use Aws\S3\S3Client;
use R2MediaSource\Config\SourceConfig;

/**
 * Builds S3 clients for R2 and reuses them for the rest of the request.
 *
 * Building an S3Client loads endpoint rules and service metadata, so a page
 * that touches several media sources, or the same one twice, should not pay
 * for it more than once.
 */
final class ClientFactory
{
    /** @var array<string, S3Client> */
    private static array $clients = [];

    /**
     * @param callable|null $httpHandler replaces the HTTP layer (tests only)
     */
    public static function get(SourceConfig $config, Credentials $credentials, ?callable $httpHandler = null): S3Client
    {
        if ($httpHandler !== null) {
            return new S3Client(self::options($config, $credentials) + ['http_handler' => $httpHandler]);
        }

        $key = hash('sha256', $config->endpoint() . "\0" . $credentials->fingerprint());

        return self::$clients[$key] ??= new S3Client(self::options($config, $credentials));
    }

    /**
     * @return array<string, mixed>
     */
    public static function options(SourceConfig $config, Credentials $credentials): array
    {
        return [
            'version' => '2006-03-01',
            'region' => 'auto',
            'endpoint' => $config->endpoint(),
            // R2's S3 endpoint addresses buckets by path; this also keeps the
            // bucket name out of the TLS hostname.
            'use_path_style_endpoint' => true,
            // Explicit credentials only. Without them the SDK walks its
            // provider chain, which reads ~/.aws files and probes instance
            // metadata endpoints with timeouts on every request.
            'credentials' => new AwsCredentials($credentials->accessKeyId, $credentials->secretAccessKey()),
            'use_aws_shared_config_files' => false,
            // Newer SDKs add CRC checksums to every upload by default; only
            // send them where the API requires it.
            'request_checksum_calculation' => 'when_required',
            'response_checksum_validation' => 'when_required',
            'retries' => ['mode' => 'standard', 'max_attempts' => 3],
            'http' => [
                'connect_timeout' => 5,
                'timeout' => 60,
            ],
        ];
    }
}
