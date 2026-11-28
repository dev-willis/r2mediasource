<?php

namespace R2MediaSource\Support;

use Aws\Exception\AwsException;
use Throwable;

/**
 * Turns exceptions into short log lines.
 *
 * AWS SDK messages embed the full request URL and parts of the response; this
 * keeps only the error code, HTTP status and request ID, which is enough to
 * diagnose a problem and to quote to Cloudflare support.
 */
final class ErrorDescriber
{
    public static function describe(Throwable $e): string
    {
        $aws = $e;
        while ($aws !== null && !$aws instanceof AwsException) {
            $aws = $aws->getPrevious();
        }

        if ($aws instanceof AwsException) {
            $parts = [
                $aws->getCommand()->getName(),
                $aws->getAwsErrorCode() ?: 'no error code',
            ];
            if ($status = $aws->getStatusCode()) {
                $parts[] = 'HTTP ' . $status;
            }
            if ($requestId = $aws->getAwsRequestId()) {
                $parts[] = 'request ' . $requestId;
            }
            if (!$aws->getResponse() && $aws->getPrevious()) {
                // Connection-level failure (DNS, TLS, timeout): no secrets in these.
                $parts[] = get_class($aws->getPrevious()) . ': ' . self::firstLine($aws->getPrevious()->getMessage());
            }

            return implode(', ', $parts);
        }

        return get_class($e) . ': ' . self::firstLine($e->getMessage());
    }

    public static function isNotFound(Throwable $e): bool
    {
        while ($e !== null) {
            if ($e instanceof AwsException) {
                return $e->getStatusCode() === 404
                    || in_array($e->getAwsErrorCode(), ['NoSuchKey', 'NotFound'], true);
            }
            $e = $e->getPrevious();
        }

        return false;
    }

    private static function firstLine(string $message): string
    {
        $line = strtok($message, "\n");

        return mb_strimwidth($line === false ? '' : $line, 0, 300, '…');
    }
}
