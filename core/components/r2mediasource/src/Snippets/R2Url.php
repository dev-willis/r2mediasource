<?php

namespace R2MediaSource\Snippets;

use MODX\Revolution\modX;
use R2MediaSource\Api\R2;
use R2MediaSource\Api\R2Exception;

/**
 * The r2Url snippet: the URL of one file.
 *
 *   [[r2Url? &source=`3` &path=`docs/report.pdf`]]          public source
 *   [[!r2Url? &source=`Private files` &path=`docs/report.pdf` &expires=`600` &download=`Report.pdf`]]
 *
 * Public sources give the public URL (&expires and &download do not apply).
 * Private sources give a presigned URL valid for &expires seconds (default:
 * the source's signed_url_ttl), only if the source has snippet_access on.
 * Call it uncached ([[!r2Url]]) for private sources, or the cached page keeps
 * a link that has expired. Problems give '' and a line in the error log.
 *
 * @internal the snippet's implementation; its properties are the interface
 */
final class R2Url
{
    public static function run(modX $modx, array $p): string
    {
        $path = trim((string)($p['path'] ?? ''));
        if (trim((string)($p['source'] ?? '')) === '' || $path === '') {
            Log::once($modx, 'r2Url', 'needs &source and &path.');

            return '';
        }
        try {
            $files = R2::source($modx, trim((string)$p['source']));
            if (!$files->isPrivate()) {
                return $files->url($path);
            }
            if (!$files->allowsSnippets()) {
                Log::once($modx, 'r2Url', 'media source "' . $files->name() . '" is private and does not allow snippets (snippet_access).');

                return '';
            }
            $expires = (int)($p['expires'] ?? 0) ?: $files->mediaSource()->getConfig()->signedUrlTtl;
            $download = trim((string)($p['download'] ?? ''));

            return $files->signedUrl($path, $expires, $download === '' ? null : $download);
        } catch (R2Exception $e) {
            Log::once($modx, 'r2Url', $e->getMessage());

            return '';
        }
    }
}
