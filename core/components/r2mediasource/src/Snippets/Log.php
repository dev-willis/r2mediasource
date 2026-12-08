<?php

namespace R2MediaSource\Snippets;

use MODX\Revolution\modX;

/**
 * @internal
 */
final class Log
{
    /** One error log line per message and request: a page may call a snippet many times. */
    public static function once(modX $modx, string $snippet, string $message): void
    {
        static $logged = [];
        if (!isset($logged[$snippet . $message])) {
            $logged[$snippet . $message] = true;
            $modx->log(modX::LOG_LEVEL_ERROR, "[r2mediasource] {$snippet}: {$message}");
        }
    }
}
