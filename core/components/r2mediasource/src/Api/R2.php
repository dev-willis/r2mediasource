<?php

namespace R2MediaSource\Api;

use MODX\Revolution\modX;
use MODX\Revolution\Sources\modMediaSource;
use R2MediaSource\Sources\R2MediaSource;

/**
 * Entry point of the PHP API:
 *
 *     $files = \R2MediaSource\Api\R2::source($modx, 3);   // id or name
 *     $url = $files->signedUrl('docs/report.pdf', 600);
 *
 * Everything in the R2MediaSource\Api namespace follows semantic versioning
 * from 1.1.0. Other classes of the package are internal.
 */
final class R2
{
    /**
     * An R2 media source, ready to use. Building it makes no request.
     *
     * @throws R2Exception not_r2_source, config
     */
    public static function source(modX $modx, int|string $idOrName): Files
    {
        $source = is_int($idOrName) || ctype_digit($idOrName)
            ? $modx->getObject(modMediaSource::class, (int)$idOrName)
            : $modx->getObject(modMediaSource::class, ['name' => $idOrName]);
        if (!$source instanceof R2MediaSource) {
            throw new R2Exception(R2Exception::NOT_R2_SOURCE, 'No Cloudflare R2 media source "' . $idOrName . '".');
        }
        if (!$source->initialize() || !$source->getConfig() || !$source->apiAdapter()) {
            throw new R2Exception(R2Exception::CONFIG, 'Media source "' . $source->get('name') . '" (' . $source->get('id')
                . ') is not usable; check its settings: ' . implode(', ', array_keys((array)$source->getErrors())) . '.');
        }

        return new Files($modx, $source);
    }
}
